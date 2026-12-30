<?php

use Illuminate\Http\UploadedFile;
use Laravel\Ai\Files\Base64Audio;
use Laravel\Ai\Files\Base64Document;
use Laravel\Ai\Files\Base64Image;
use Statikbe\FilamentSolaris\Support\UploadedAttachment;

// Plain UploadedFiles: in tests a Livewire upload reports its stored type and never looks at the contents.
it('detects the type from the contents, then the browser, then the extension', function (string $name, string $contents, string $browserType, string $class, string $mimeType) {
    $path = tempnam(sys_get_temp_dir(), 'solaris');
    file_put_contents($path, $contents);

    try {
        $file = UploadedAttachment::make(new UploadedFile($path, $name, $browserType, test: true));
    } finally {
        unlink($path);
    }

    expect($file)->toBeInstanceOf($class)
        ->and($file->toArray()['mime'])->toBe($mimeType);
})->with(function (): array {
    $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
    $unknown = "\x00\x01\x02\x03\xF7\xF6\xF5\x00\x07";
    $generic = 'application/octet-stream';

    return [
        'JPEG contents' => ['photo.jpg', $jpeg, $generic, Base64Image::class, 'image/jpeg'],
        'JPEG contents over a wrong name and browser type' => ['photo.bin', $jpeg, 'text/plain', Base64Image::class, 'image/jpeg'],
        'PDF contents' => ['list.pdf', "%PDF-1.4\n%\xE2\xE3\n", $generic, Base64Document::class, 'application/pdf'],
        'browser type' => ['photo', $unknown, 'image/heic', Base64Image::class, 'image/heic'],
        'image extension' => ['photo.HEIC', $unknown, $generic, Base64Image::class, 'image/heic'],
        'audio extension' => ['clip.mp3', $unknown, $generic, Base64Audio::class, 'audio/mpeg'],
        'document extension' => ['list.pdf', $unknown, $generic, Base64Document::class, 'application/pdf'],
        'nothing known' => ['file.zzz', $unknown, $generic, Base64Document::class, $generic],
    ];
});
