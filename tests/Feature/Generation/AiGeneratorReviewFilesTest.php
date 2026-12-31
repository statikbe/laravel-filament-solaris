<?php

use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\LocalImage;
use Laravel\Ai\Files\StoredImage;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 69: a staged run keeps one copy of its uploads on the review disk, and
 * everything that carries them holds the path.
 */

beforeEach(function () {
    Sleep::fake();
    RecordingStagedRunConfigurator::reset();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    $laravel = dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations';
    if (! Schema::hasTable('job_batches')) {
        foreach (glob($laravel.'/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
    if (! Schema::hasTable('users')) {
        foreach (glob($laravel.'/*_create_users_table.php') as $file) {
            (include $file)->up();
        }
    }
    if (! Schema::hasTable('notifications')) {
        foreach (glob($laravel.'/notifications/*_create_notifications_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** A JPEG header, so a disk that looks at the contents also says image/jpeg. */
const REVIEW_STAGING_JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

function reviewStagingPhoto(): Base64Image
{
    return (new Base64Image(base64_encode(REVIEW_STAGING_JPEG), 'image/jpeg'))->as('page.jpg');
}

/** @param  array<int, mixed>|null  $files */
function reviewStagingGenerator(?Rows $rows = null, ?array $files = null): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Read every word.')
        ->forUser(NotifiableUser::query()->firstOrCreate(['email' => 'files@x.test'], ['name' => 'F', 'password' => 'x']))
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows($rows ?? Rows::extract())
        ->resultsTo(Create::records())
        ->attachments($files ?? [reviewStagingPhoto()]);
}

/** @return array<int, string> */
function reviewStagingFiles(): array
{
    return Storage::disk(reviewStagingDisk())->allFiles();
}

function reviewStagingDisk(): string
{
    return FilamentSolaris::config()->getReviewFilesDisk();
}

dataset('staging', ['stageInline', 'stageQueued']);

dataset('review staging rows', [
    'from scratch' => [fn (): Rows => Rows::extract()],
    'batched' => [fn (): Rows => Rows::from([['title' => 't']])],
    'one per call' => [fn (): Rows => Rows::from([['title' => 't']])->onePerCall()],
]);

it('keeps one copy', function (string $method, Closure $rows) {
    $run = reviewStagingGenerator($rows())->{$method}()->refresh();

    $base64 = base64_encode(REVIEW_STAGING_JPEG);
    [$file] = AiGenerator::stagedFiles($run);

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and(reviewStagingFiles())->toHaveCount(1)
        ->and($run->meta)->toHaveKey(ReviewFiles::META)
        ->and(serialize(Crypt::decrypt($run->meta['review']['config'])))->not->toContain($base64)
        ->and($file)->toBeInstanceOf(StoredImage::class)
        ->and($file->content())->toBe(REVIEW_STAGING_JPEG);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->attachments->count() === 1
        && $prompt->attachments->first() instanceof StoredImage
        && $prompt->attachments->first()->mimeType() === 'image/jpeg');
})->with('staging')->with('review staging rows');

it('puts no file contents in the queued jobs', function (Closure $rows) {
    Bus::fake();

    reviewStagingGenerator($rows())->stageQueued();

    Bus::assertBatched(function (PendingBatch $batch): bool {
        $jobs = serialize($batch->jobs->all());

        expect($jobs)->toContain('stored-image')
            ->not->toContain(base64_encode(REVIEW_STAGING_JPEG));

        return true;
    });
})->with('review staging rows');

it('stages twice with the same generator', function (string $method) {
    $generator = reviewStagingGenerator();

    $first = $generator->{$method}();
    $second = $generator->{$method}();

    expect(reviewStagingFiles())->toHaveCount(2);

    Storage::disk(reviewStagingDisk())->deleteDirectory("solaris-reviews/{$first->id}");

    expect(AiGenerator::stagedFiles($second->refresh())[0]->content())->toBe(REVIEW_STAGING_JPEG);
})->with('staging');

it('leaves a run without files alone', function (string $method) {
    $run = reviewStagingGenerator(files: [])->{$method}()->refresh();

    expect($run->meta)->not->toHaveKey(ReviewFiles::META)
        ->and(Storage::disk(reviewStagingDisk())->allDirectories())->toBe([])
        ->and(AiGenerator::stagedFiles($run))->toBe([]);
})->with('staging');

it('fails the run when a file cannot be stored', function (string $method) {
    Bus::fake();
    config()->set('filament-solaris.batch_tracking.review.files.disk', 'no-such-disk');

    expect(fn () => reviewStagingGenerator()->{$method}())->toThrow(InvalidArgumentException::class, 'no-such-disk');

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Failed);
    AiGenerator::assertNotCalled();
    Bus::assertNothingBatched();
})->with('staging');

it('has no files to give for a run whose config cannot be read', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Staged, 'meta' => ['review' => ['config' => 'garbage']]]);

    expect(AiGenerator::stagedFiles($run))->toBe([]);
});

it('still sends the contents from runQueued() without a review', function () {
    Bus::fake();

    reviewStagingGenerator()->runQueued();

    Bus::assertBatched(fn (PendingBatch $batch): bool => str_contains(serialize($batch->jobs->all()), base64_encode(REVIEW_STAGING_JPEG)));
    expect(reviewStagingFiles())->toBe([]);
});

it('refuses a local file before stageQueued() creates a run', function () {
    $generator = reviewStagingGenerator(files: [new LocalImage(__FILE__)])->reviewUsing(RecordingStagedRunConfigurator::class);

    expect(fn () => $generator->stageQueued())->toThrow(RuntimeException::class, 'disk-backed');

    expect(SolarisBatchRun::count())->toBe(0);
});
