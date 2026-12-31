<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Ai\Files\File;
use League\Flysystem\UnableToRetrieveMetadata;
use LogicException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Http\Controllers\ReviewFileController;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Throwable;

/**
 * Describes the files a run was generated from to its reviewer, and links to
 * them (spec 69). {@see ReviewFileController} serves them.
 */
final readonly class ReviewFile
{
    public const ROUTE = 'filament-solaris.review-file';

    public const IMAGE = 'image';

    public const PDF = 'pdf';

    public const AUDIO = 'audio';

    /** Served, but never inline: a browser can't show it, or it could run scripts. */
    public const DOWNLOAD = 'download';

    /** On someone else's server: linked to, never fetched. */
    public const LINK = 'link';

    /** Out of our reach (with the AI provider, on S3): only its name is shown. */
    public const NAME = 'name';

    public const MISSING = 'missing';

    /** The images every current browser shows. No SVG: it can hold scripts. */
    private const INLINE_IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];

    /**
     * The run's files as the review shows them. Never throws. Asks the disk of
     * every stored file for its type, so call it once per mounted review.
     *
     * @return list<array{index: int, name: string, kind: string, url: ?string}> `url` only for {@see self::LINK}
     */
    public static function describe(SolarisBatchRun $run): array
    {
        $files = [];

        foreach (array_values(AiGenerator::stagedFiles($run)) as $index => $file) {
            $kind = self::kindOf($file);

            $files[] = [
                'index' => $index,
                'name' => self::nameOf($file, $index),
                'kind' => $kind,
                'url' => $kind === self::LINK ? self::dataOf($file)['url'] : null,
            ];
        }

        return $files;
    }

    /** How the file is shown: one of the constants above. Never throws. */
    public static function kindOf(File $file): string
    {
        return self::inspect($file)['kind'];
    }

    /**
     * The kind together with the type it was decided on, so a file is sent as
     * exactly that type. `type` is only set for the kinds that are served.
     * Never throws: a disk that fails is reported and its file is missing.
     *
     * @return array{kind: string, type: ?string}
     */
    public static function inspect(File $file): array
    {
        try {
            $data = self::dataOf($file);

            return match (strstr($data['type'] ?? '', '-', true)) {
                'stored' => self::inspectStored($data['disk'] ?? null, $data['path']),
                'base64' => self::inspectType($data['mime'] ?? null),
                'remote' => ['kind' => preg_match('#^https?://#i', $data['url']) === 1 ? self::LINK : self::NAME, 'type' => null],
                default => ['kind' => self::NAME, 'type' => null],
            };
        } catch (Throwable $e) {
            report($e);

            return ['kind' => self::MISSING, 'type' => null];
        }
    }

    /**
     * The file's name as text that can be shown: names come from uploads, so
     * control characters, broken UTF-8 (which JSON refuses) and characters that
     * turn the text direction around (which can disguise an extension) are taken out.
     */
    public static function nameOf(File $file, int $index): string
    {
        $name = trim((string) preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', mb_scrub((string) $file->name(), 'UTF-8')));

        return $name === '' ? 'file-'.($index + 1) : $name;
    }

    /**
     * A signed link to one of the run's files, for the user signed in on `$guard`
     * and nobody else. The controller checks that this user may review the run.
     *
     * Valid from the start of the current half hour for an hour, so at least 30
     * minutes. That keeps the link the same within the half hour, and the browser
     * doesn't load the file again each time the review renders.
     *
     * @throws LogicException when nobody is signed in on `$guard`
     */
    public static function url(SolarisBatchRun $run, int $index, string $guard, bool $download = false): string
    {
        $viewer = auth()->guard($guard)->user()
            ?? throw new LogicException("Links to review files are made for the user who reviews the run, but nobody is signed in on guard [{$guard}].");

        $halfHour = 30 * 60;
        $start = intdiv(now()->getTimestamp(), $halfHour) * $halfHour;

        return URL::temporarySignedRoute(self::ROUTE, now()->setTimestamp($start + 2 * $halfHour), [
            'run' => $run->id,
            'index' => $index,
            'guard' => $guard,
            'viewer' => (string) $viewer->getAuthIdentifier(),
            ...($download ? ['download' => 1] : []),
        ]);
    }

    /** @return array{kind: string, type: ?string} */
    private static function inspectStored(?string $disk, string $path): array
    {
        $disk = Storage::disk($disk);

        // Asked first, as some disks derive a type from the path alone.
        if (! $disk->exists($path)) {
            return ['kind' => self::MISSING, 'type' => null];
        }

        try {
            return self::inspectType($disk->mimeType($path) ?: null);
        } catch (UnableToRetrieveMetadata) {
            // There, but of an unknown type: thrown by disks configured with `throw`.
            return self::inspectType(null);
        }
    }

    /**
     * Decide on the bare type: a detected one can carry parameters or capitals.
     *
     * @return array{kind: string, type: string}
     */
    private static function inspectType(?string $type): array
    {
        $type = strtolower(trim(explode(';', (string) $type, 2)[0]));

        $kind = match (true) {
            in_array($type, self::INLINE_IMAGES, true) => self::IMAGE,
            $type === 'application/pdf' => self::PDF,
            // The whole type is checked, as it becomes a response header.
            preg_match('#^audio/[a-z0-9.+-]+$#D', $type) === 1 => self::AUDIO,
            default => self::DOWNLOAD,
        };

        return ['kind' => $kind, 'type' => $kind === self::DOWNLOAD ? 'application/octet-stream' : $type];
    }

    /** @return array<string, mixed> */
    private static function dataOf(File $file): array
    {
        return $file instanceof Arrayable ? $file->toArray() : [];
    }
}
