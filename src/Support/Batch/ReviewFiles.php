<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Files\File;
use RuntimeException;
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
     * leave files nobody knows of. A failed write removes the folder and throws.
     *
     * @param  array<int, File>  $files
     * @return array<int, File> same order and count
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

        $disk = FilamentSolaris::config()->getReviewFilesDisk();
        $directory = FilamentSolaris::config()->getReviewFilesDirectory();

        $run->meta = [...($run->meta ?? []), self::META => ['disk' => $disk, 'directory' => $directory]];
        $run->save();

        $folder = ltrim("{$directory}/{$run->id}", '/');

        try {
            foreach ($contents as $key => $data) {
                $files[$key] = $this->write($disk, $folder, $key + 1, $data);
            }
        } catch (Throwable $e) {
            rescue(fn () => Storage::disk($disk)->deleteDirectory($folder));

            throw $e;
        }

        return $files;
    }

    /**
     * Write one file and describe it as laravel/ai's stored file. The MIME type
     * goes along for disks that answer with what they were given (S3); the
     * extension carries it for those that look at the file.
     *
     * @param  array<string, mixed>  $data  the `base64-*` file as an array
     */
    private function write(string $disk, string $folder, int $number, array $data): File
    {
        $mimeType = $data['mime'] ?? null;
        $extension = ($mimeType === null ? null : MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? null) ?? 'bin';
        $path = "{$folder}/{$number}-".Str::random(16).".{$extension}";

        $written = Storage::disk($disk)->put(
            $path,
            base64_decode($data['base64']),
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
