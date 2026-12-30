<?php

namespace Statikbe\FilamentSolaris\Support;

use Illuminate\Http\UploadedFile;
use Laravel\Ai\Files\Audio;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\Image;
use Symfony\Component\Mime\MimeTypes;

/**
 * Turns an uploaded file into the laravel/ai file to send. The type comes from
 * the contents, then the browser, then the extension: a Livewire upload reports
 * `application/octet-stream` as its browser type, which providers refuse.
 */
final class UploadedAttachment
{
    private const UNKNOWN_MIME_TYPE = 'application/octet-stream';

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'svg', 'heic', 'avif'];

    private const AUDIO_EXTENSIONS = ['mp3', 'wav', 'm4a', 'ogg', 'flac', 'aac', 'opus'];

    /**
     * Base64-backed, so it also travels to a queue worker.
     */
    public static function make(UploadedFile $file): File
    {
        $name = $file->getClientOriginalName();
        $mimeType = self::known($file->getMimeType()) ?? self::known($file->getClientMimeType());
        $type = self::resolveType($name, $mimeType);
        $mimeType = self::mimeTypeFor($type, $name, $mimeType);

        return match ($type) {
            Image::class => Image::fromUpload($file, $mimeType),
            Document::class => Document::fromUpload($file, $mimeType),
            // Audio has no fromUpload(); build a Base64Audio directly so the
            // base64 + mime resolution stays consistent across all three types.
            default => Audio::fromBase64(base64_encode($file->getContent()), $mimeType),
        };
    }

    /**
     * The laravel/ai Files\* class for a MIME type and filename. An image or
     * audio MIME type wins; otherwise the extension decides, since uploads and
     * storage often report a generic type. Anything else is a Document, so the
     * provider decides whether to accept it.
     *
     * @return class-string<File>
     */
    public static function resolveType(string $filename, ?string $mimeType): string
    {
        if ($mimeType !== null) {
            if (str_starts_with($mimeType, 'image/')) {
                return Image::class;
            }

            if (str_starts_with($mimeType, 'audio/')) {
                return Audio::class;
            }
        }

        $extension = self::extension($filename);

        return match (true) {
            in_array($extension, self::IMAGE_EXTENSIONS, true) => Image::class,
            in_array($extension, self::AUDIO_EXTENSIONS, true) => Audio::class,
            default => Document::class,
        };
    }

    /**
     * The MIME type to send: the extension's when none is known, or when the
     * known one is not of the kind the extension decided on.
     *
     * @param  class-string<File>  $type
     */
    private static function mimeTypeFor(string $type, string $filename, ?string $mimeType): string
    {
        $prefix = match ($type) {
            Image::class => 'image/',
            Audio::class => 'audio/',
            default => '',
        };

        if ($mimeType !== null && str_starts_with($mimeType, $prefix)) {
            return $mimeType;
        }

        return MimeTypes::getDefault()->getMimeTypes(self::extension($filename))[0]
            ?? $mimeType
            ?? self::UNKNOWN_MIME_TYPE;
    }

    private static function known(?string $mimeType): ?string
    {
        return blank($mimeType) || $mimeType === self::UNKNOWN_MIME_TYPE ? null : $mimeType;
    }

    private static function extension(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }
}
