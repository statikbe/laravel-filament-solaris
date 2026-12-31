<?php

use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Files\Base64Audio;
use Laravel\Ai\Files\Base64Document;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\Base64Video;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\ProviderDocument;
use Laravel\Ai\Files\RemoteImage;
use Laravel\Ai\Files\StoredAudio;
use Laravel\Ai\Files\StoredDocument;
use Laravel\Ai\Files\StoredImage;
use Laravel\Ai\Files\StoredVideo;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;

beforeEach(function () {
    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
});

afterEach(function () {
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function reviewRun(): SolarisBatchRun
{
    return SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing, 'meta' => runMeta()]);
}

function jpegFile(?string $name = 'page.jpg', string $contents = 'jpeg-bytes'): Base64Image
{
    return (new Base64Image(base64_encode($contents), 'image/jpeg'))->as($name);
}

it('stores files with contents and leaves the others alone', function () {
    Storage::fake('local');
    $run = reviewRun();
    $others = [
        new StoredDocument('app.pdf', 's3'),
        new RemoteImage('https://example.com/a.jpg'),
        new ProviderDocument('file-123'),
    ];

    $files = app(ReviewFiles::class)->store($run, [jpegFile(), ...$others]);

    expect($files)->toHaveCount(4)
        ->and($files[0])->toBeInstanceOf(StoredImage::class)
        ->and($files[0]->name())->toBe('page.jpg')
        ->and($files[0]->disk)->toBe('local')
        ->and($files[0]->content())->toBe('jpeg-bytes')
        ->and($files[0]->path)->toMatch("#^solaris-reviews/{$run->id}/1-[A-Za-z0-9]{16}\.jpg$#")
        ->and(Storage::disk('local')->getVisibility($files[0]->path))->toBe('private')
        ->and(array_slice($files, 1))->toBe($others);
});

it('swaps each kind of file for its stored counterpart', function (File $file, string $stored) {
    Storage::fake('local');

    [$swapped] = app(ReviewFiles::class)->store(reviewRun(), [$file]);

    expect($swapped)->toBeInstanceOf($stored)
        ->and(Storage::disk('local')->get($swapped->path))->toBe('contents');
})->with([
    'image' => [fn () => new Base64Image(base64_encode('contents'), 'image/png'), StoredImage::class],
    'document' => [fn () => new Base64Document(base64_encode('contents'), 'application/pdf'), StoredDocument::class],
    'audio' => [fn () => new Base64Audio(base64_encode('contents'), 'audio/mpeg'), StoredAudio::class],
    'video' => [fn () => new Base64Video(base64_encode('contents'), 'video/mp4'), StoredVideo::class],
]);

it('reads the type of a file without one from its contents', function () {
    $disk = Storage::fake('local');
    $options = null;

    $spy = Mockery::mock($disk);
    $spy->shouldReceive('put')->andReturnUsing(function (string $path, string $contents, array $given) use ($disk, &$options) {
        $options = $given;

        return $disk->put($path, $contents, $given);
    });
    Storage::set('local', $spy);

    [$file] = app(ReviewFiles::class)->store(reviewRun(), [new Base64Document(base64_encode("%PDF-1.4\n"))]);

    expect($file->name())->toBe('file-1.pdf')
        ->and($file->path)->toEndWith('.pdf')
        ->and($options['ContentType'])->toBe('application/pdf');
});

it('keeps two files with the same name', function () {
    Storage::fake('local');
    $run = reviewRun();

    [$first, $second] = app(ReviewFiles::class)->store($run, [jpegFile(contents: 'one'), jpegFile(contents: 'two')]);

    expect($first->path)->toStartWith("solaris-reviews/{$run->id}/1-")
        ->and($second->path)->toStartWith("solaris-reviews/{$run->id}/2-")
        ->and([$first->content(), $second->content()])->toBe(['one', 'two'])
        ->and([$first->name(), $second->name()])->toBe(['page.jpg', 'page.jpg']);
});

it('names an unnamed file', function () {
    Storage::fake('local');

    [$image, $unknown, $untyped] = app(ReviewFiles::class)->store(reviewRun(), [
        jpegFile(name: null),
        new Base64Document(base64_encode('x'), 'application/x-nothing-known'),
        new Base64Document(base64_encode("\x00\x01\x02\x03")),
    ]);

    expect($image->name())->toBe('file-1.jpg')
        ->and($unknown->name())->toBe('file-2.bin')
        ->and($unknown->path)->toEndWith('.bin')
        ->and($untyped->path)->toEndWith('.bin');
});

it('records the disk and directory on the run', function () {
    $disk = Storage::fake('local');
    config(['filament-solaris.batch_tracking.review.files.directory' => '/reviews/']);
    $run = reviewRun();
    $recordedAtWrite = null;

    $spy = Mockery::mock($disk);
    $spy->shouldReceive('put')->andReturnUsing(function (...$arguments) use ($disk, $run, &$recordedAtWrite) {
        $recordedAtWrite = SolarisBatchRun::find($run->id)->meta[ReviewFiles::META] ?? null;

        return $disk->put(...$arguments);
    });
    Storage::set('local', $spy);

    [$file] = app(ReviewFiles::class)->store($run, [jpegFile()]);

    expect($recordedAtWrite)->toBe(['disk' => 'local', 'directory' => 'reviews'])
        ->and($file->path)->toStartWith("reviews/{$run->id}/")
        ->and($run->fresh()->meta)->toBe(runMeta([ReviewFiles::META => ['disk' => 'local', 'directory' => 'reviews']]));
});

it('records nothing when no file needs storing', function () {
    $run = reviewRun();

    app(ReviewFiles::class)->store($run, [new StoredDocument('app.pdf', 's3')]);

    expect($run->fresh()->meta)->not->toHaveKey(ReviewFiles::META);
});

it('cleans up and throws when a write fails', function (bool $throws) {
    $disk = Storage::fake('local');
    $disk->put('solaris-reviews/other-run/1-a.jpg', 'keep');
    $run = reviewRun();
    $writes = 0;

    $spy = Mockery::mock($disk);
    $spy->shouldReceive('put')->andReturnUsing(function (...$arguments) use ($disk, $throws, &$writes) {
        if (++$writes === 1) {
            return $disk->put(...$arguments);
        }

        return $throws ? throw new RuntimeException('disk full') : false;
    });
    Storage::set('local', $spy);

    expect(fn () => app(ReviewFiles::class)->store($run, [jpegFile(), jpegFile()]))
        ->toThrow(RuntimeException::class);

    expect($writes)->toBe(2)
        ->and($disk->directoryExists("solaris-reviews/{$run->id}"))->toBeFalse()
        ->and($disk->exists('solaris-reviews/other-run/1-a.jpg'))->toBeTrue();
})->with(['put returns false' => false, 'put throws' => true]);

dataset('generator fakes', [
    'AiGenerator::fake()' => [fn () => AiGenerator::fake()],
    'AiGenerator::fakeEach()' => [fn () => AiGenerator::fakeEach([])],
    'AiGenerateAction::fake()' => [fn () => AiGenerateAction::fake()],
    'AiGenerateAction::fakeError()' => [fn () => AiGenerateAction::fakeError()],
]);

it('fakes use a disk of their own', function (Closure $fake) {
    $fake();

    expect(FilamentSolaris::config()->getReviewFilesDisk())->toBe('solaris-review-testing')
        ->and(Storage::disk('solaris-review-testing')->path(''))->toContain('framework/testing/disks/')
        ->and(Storage::disk('local')->path(''))->not->toContain('framework/testing/disks/');
})->with('generator fakes');

it('keeps a review disk the test faked', function (Closure $fake) {
    Storage::fake('local')->put('kept.txt', 'x');

    $fake();

    expect(FilamentSolaris::config()->getReviewFilesDisk())->toBe('local')
        ->and(Storage::disk('local')->exists('kept.txt'))->toBeTrue();
})->with('generator fakes');
