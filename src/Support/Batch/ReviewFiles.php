<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use finfo;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Files\File;
use RuntimeException;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Keeps one copy of a run's uploaded files on a private disk, so its config,
 * jobs, AI calls and conversation hold a path instead of the contents (spec 69).
 */
class ReviewFiles
{
    /** The run's `meta` key with the disk and directory its files went to. */
    public const META = 'review_files';

    /**
     * Swap every file with contents of its own (`base64-*`) for its stored
     * laravel/ai counterpart in `{directory}/{run id}`. Files that live
     * elsewhere (a disk, a URL, the provider, a local path) are returned as they are.
     *
     * The disk and directory are saved on the run before the first write, as the
     * settings may change before the folder is deleted and a crash must not
     * leave files nobody knows of. A failed write removes the folder and throws,
     * and so does a surrounding transaction that rolls the run back.
     *
     * A run already in review (one opened on 0.5) is only marked while it still
     * is. A failed write then removes no more than this call wrote: another
     * request may have stored the files just before, as their only copy.
     *
     * @param  array<int, File>  $files
     * @return array<int, File> same order and count
     *
     * @throws InvalidArgumentException when the configured disk or directory is one {@see delete()} would refuse
     * @throws StagedRunException when the run in review was closed meanwhile
     */
    public function store(SolarisBatchRun $run, array $files): array
    {
        $files = array_values($files);
        $contents = [];

        foreach ($files as $key => $file) {
            $data = $file instanceof Arrayable ? $file->toArray() : [];

            if (str_starts_with($data['type'] ?? '', 'base64-')) {
                $contents[$key] = $data;
            }
        }

        if ($contents === []) {
            return $files;
        }

        $disk = $this->diskName(FilamentSolaris::config()->getReviewFilesDisk());
        $directory = FilamentSolaris::config()->getReviewFilesDirectory();
        $folder = $this->folder($run, $directory);

        $run->meta = [...($run->meta ?? []), self::META => ['disk' => $disk, 'directory' => $directory]];
        $inReview = $run->status === BatchRunStatus::Staged;

        if (! $inReview) {
            $run->save();
        } elseif (! $run->saveWhileStaged()) {
            $run->refresh();

            throw StagedRunException::notStaged($run);
        }

        $this->deleteAfterRollBack($run);
        $paths = [];

        try {
            foreach ($contents as $key => $data) {
                $files[$key] = $this->write($disk, $folder, $key + 1, $data, $paths);
            }
        } catch (Throwable $e) {
            $inReview
                ? rescue(fn () => Storage::disk($disk)->delete($paths))
                : $this->delete($run);

            throw $e;
        }

        return $files;
    }

    /**
     * Delete the run's folder from the disk it was stored on, which the settings
     * may no longer name. Only ever `{directory}/{run id}`, built from the run's
     * id. Never throws, as it must not break an approve or discard: a failure is
     * reported with the disk and folder, and the caller keeps the run's marker so
     * pruning can try again.
     *
     * @return bool whether nothing is left (also when nothing was stored)
     */
    public function delete(SolarisBatchRun $run): bool
    {
        try {
            $stored = $run->meta[self::META] ?? null;

            if ($stored === null) {
                return true;
            }

            $folder = $this->folder($run, $stored['directory'] ?? null);
            $disk = Storage::disk($this->diskName($stored['disk'] ?? null));

            // Some disks answer false for a folder that is not there.
            if (! $disk->deleteDirectory($folder) && $disk->allFiles($folder) !== []) {
                throw new RuntimeException('The disk did not delete all files.');
            }

            return true;
        } catch (Throwable $e) {
            // As noted on the run, which may be what was refused.
            $noted = static fn (mixed $value): string => is_string($value) ? $value : get_debug_type($value);
            $disk = $noted($stored['disk'] ?? null);
            $directory = $noted($stored['directory'] ?? null);

            report(new RuntimeException(
                "Could not delete the review files of run [{$run->id}] (disk [{$disk}], folder [{$directory}/{$run->id}]): {$e->getMessage()}",
                previous: $e,
            ));

            return false;
        }
    }

    /**
     * Delete the folder when a surrounding transaction rolls back, as the run
     * that knows of it is then gone, or no longer does. The database decides:
     * Laravel ties the callback to the innermost open transaction, which may be
     * on another connection and say nothing about this run.
     */
    private function deleteAfterRollBack(SolarisBatchRun $run): void
    {
        $stored = (new SolarisBatchRun)->forceFill(['id' => $run->id, 'meta' => [self::META => $run->meta[self::META]]]);

        $run->getConnection()->afterRollBack(fn () => rescue(function () use ($stored): void {
            $current = SolarisBatchRun::query()->find($stored->id, ['id', 'meta']);

            if (! isset($current->meta[self::META])) {
                $this->delete($stored);
            }
        }));
    }

    /**
     * The run's own folder. Refuses a directory or run id that could make it
     * anything else, as the whole folder is deleted later.
     */
    private function folder(SolarisBatchRun $run, mixed $directory): string
    {
        if (! is_string($directory) || trim($directory, '/ ') === '' || str_contains($directory, '..')) {
            throw new InvalidArgumentException('The directory for review files (batch_tracking.review.files.directory) must be a folder name without "..".');
        }

        if (! Str::isUuid($run->id)) {
            throw new InvalidArgumentException('Review files need a run with a UUID.');
        }

        return trim($directory, '/')."/{$run->id}";
    }

    /** Refuses a blank name, for which Storage would take the app's default disk. */
    private function diskName(mixed $disk): string
    {
        if (! is_string($disk) || $disk === '') {
            throw new InvalidArgumentException('The disk for review files (batch_tracking.review.files.disk) must have a name.');
        }

        return $disk;
    }

    /**
     * Write one file and describe it as laravel/ai's stored file. The MIME type
     * goes along for disks that answer with what they were given (S3); the
     * extension carries it for those that look at the file. A file without one
     * gets the type its contents show.
     *
     * @param  array<string, mixed>  $data  the `base64-*` file as an array
     * @param  array<int, string>  $paths  the path is added before the write, so a failed one can be cleaned up
     */
    private function write(string $disk, string $folder, int $number, array $data, array &$paths): File
    {
        $contents = base64_decode($data['base64']);
        $mimeType = $data['mime'] ?? ((new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: null);
        $extensions = $mimeType === null ? [] : MimeTypes::getDefault()->getExtensions($mimeType);
        $extension = $extensions[0] ?? 'bin';
        $path = "{$folder}/{$number}-".Str::random(16).".{$extension}";

        $paths[] = $path;

        $written = Storage::disk($disk)->put(
            $path,
            $contents,
            array_filter(['visibility' => 'private', 'ContentType' => $mimeType]),
        );

        if ($written === false) {
            throw new RuntimeException("Could not store a review file on disk [{$disk}].");
        }

        return File::fromArray([
            'type' => Str::replaceFirst('base64-', 'stored-', $data['type']),
            'path' => $path,
            'disk' => $disk,
            'name' => $data['name'] ?? "file-{$number}.{$extension}",
        ]) ?? throw new RuntimeException("Could not describe the stored review file of type [{$data['type']}].");
    }
}
