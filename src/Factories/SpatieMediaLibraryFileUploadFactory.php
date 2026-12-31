<?php

namespace Statikbe\FilamentSolaris\Factories;

use Illuminate\Support\Str;
use Laravel\Ai\Files\File;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Attachment-resolution variant of FileUploadFactory for Filament's
 * `SpatieMediaLibraryFileUpload` component. Inherits all other factory
 * behaviour (response schema, write-back) from the parent for v1.
 *
 * Spatie symbols are referenced lazily inside method bodies and gated on
 * `class_exists()`, so the package autoloads cleanly even when Spatie's
 * media-library isn't installed.
 */
class SpatieMediaLibraryFileUploadFactory extends FileUploadFactory
{
    /**
     * {@inheritDoc}
     *
     * Spatie's state holds fresh uploads (`[key => TemporaryUploadedFile]`) and
     * the record's media (`[mediaUuid => mediaUuid]`, set by
     * `SpatieMediaLibraryFileUpload::loadStateFromRelationshipsUsing`), never a
     * path. A string is therefore only looked up as a media UUID: the state
     * comes from the browser, and Filament's path protection is off for this
     * component, so a path in it can only be made up.
     *
     * @return array<int, File>
     */
    public static function toAttachments(mixed $value, ?string $disk): array
    {
        [$strings, $uploads] = collect(is_array($value) ? $value : [$value])->partition(fn (mixed $entry): bool => is_string($entry));

        return [
            ...self::resolveFromMediaUuids($strings->filter(fn (string $entry): bool => Str::isUuid($entry))->values()->all()),
            ...parent::toAttachments($uploads->all(), $disk),
        ];
    }

    /**
     * @param  array<int, string>  $uuids
     * @return array<int, File>
     */
    private static function resolveFromMediaUuids(array $uuids): array
    {
        if ($uuids === [] || ! class_exists(Media::class)) {
            return [];
        }

        /** @var class-string<Media> $mediaClass */
        $mediaClass = (string) config(
            'media-library.media_model',
            Media::class,
        );

        $records = $mediaClass::query()->whereIn('uuid', $uuids)->get();

        return $records->map(fn ($media): File => self::storedAttachmentFor(
            self::resolveAttachmentType($media->file_name, $media->mime_type),
            $media->getPathRelativeToRoot(),
            $media->disk,
        ))->all();
    }
}
