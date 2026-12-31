<?php

use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\LocalImage;
use Laravel\Ai\Files\StoredImage;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingRowHandler;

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

    if (! Schema::hasTable('agent_conversations')) {
        (require dirname(__DIR__, 3).'/vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('agent_conversation_messages');
    Schema::dropIfExists('agent_conversations');
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function reviewStagingPhoto(): Base64Image
{
    return (new Base64Image(base64_encode(JPEG_CONTENTS), 'image/jpeg'))->as('page.jpg');
}

/** @param  array<int, mixed>|null  $files */
function reviewStagingGenerator(?Rows $rows = null, ?array $files = null, Create|Handle|null $destination = null): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Read every word.')
        ->forUser(NotifiableUser::query()->firstOrCreate(['email' => 'files@x.test'], ['name' => 'F', 'password' => 'x']))
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows($rows ?? Rows::extract())
        ->resultsTo($destination ?? Create::records())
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

    $base64 = base64_encode(JPEG_CONTENTS);
    [$file] = AiGenerator::stagedFiles($run);

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and(reviewStagingFiles())->toHaveCount(1)
        ->and($run->meta)->toHaveKey(ReviewFiles::META)
        ->and(serialize(Crypt::decrypt($run->meta['review']['config'])))->not->toContain($base64)
        ->and($file)->toBeInstanceOf(StoredImage::class)
        ->and($file->content())->toBe(JPEG_CONTENTS);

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
            ->not->toContain(base64_encode(JPEG_CONTENTS));

        return true;
    });
})->with('review staging rows');

it('stages twice with the same generator', function (string $method) {
    $generator = reviewStagingGenerator();

    $first = $generator->{$method}();
    $second = $generator->{$method}();

    expect(reviewStagingFiles())->toHaveCount(2);

    Storage::disk(reviewStagingDisk())->deleteDirectory("solaris-reviews/{$first->id}");

    expect(AiGenerator::stagedFiles($second->refresh())[0]->content())->toBe(JPEG_CONTENTS);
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

    Bus::assertBatched(fn (PendingBatch $batch): bool => str_contains(serialize($batch->jobs->all()), base64_encode(JPEG_CONTENTS)));
    expect(reviewStagingFiles())->toBe([]);
});

it('refuses a local file before stageQueued() creates a run', function () {
    $generator = reviewStagingGenerator(files: [new LocalImage(__FILE__)])->reviewUsing(RecordingStagedRunConfigurator::class);

    expect(fn () => $generator->stageQueued())->toThrow(RuntimeException::class, 'disk-backed');

    expect(SolarisBatchRun::count())->toBe(0);
});

// ── Deleting when the review closes ──────────────────────────

/** The run's folder on the review disk. */
function reviewStagingFolder(SolarisBatchRun $run): string
{
    return "solaris-reviews/{$run->id}";
}

/** Nothing of the run's uploads is left: no folder, no marker, no file in its config. */
function expectReviewFilesGone(SolarisBatchRun $run): void
{
    $run = $run->fresh();

    expect(Storage::disk(reviewStagingDisk())->directoryExists(reviewStagingFolder($run)))->toBeFalse()
        ->and($run->meta)->not->toHaveKey(ReviewFiles::META)
        ->and(Crypt::decrypt($run->meta['review']['config'])->attachments)->toBe([])
        ->and(AiGenerator::stagedFiles($run))->toBe([]);
}

/** Make the review disk refuse to delete; returns the disk that still works. */
function breakReviewDiskDeletes(): Filesystem
{
    $disk = Storage::disk(reviewStagingDisk());
    $broken = Mockery::mock($disk);
    $broken->shouldReceive('deleteDirectory')->andThrow(new RuntimeException('disk down'));
    Storage::set(reviewStagingDisk(), $broken);

    return $disk;
}

it('deletes the files when the run closes', function (Closure $close, BatchRunStatus $status) {
    // Another run's files are never touched.
    Storage::disk(reviewStagingDisk())->put('solaris-reviews/other-run/1-a.jpg', 'keep');

    $run = $close();

    expect($run->fresh()->status)->toBe($status)
        ->and($run->fresh()->meta)->toHaveKeys(['userInput', 'completionHandlers', 'staging', 'review'])
        ->and(reviewStagingFiles())->toBe(['solaris-reviews/other-run/1-a.jpg']);
    expectReviewFilesGone($run);
})->with([
    'inline approve' => [function () {
        $generator = reviewStagingGenerator();
        $run = $generator->stageInline();
        $generator->commit($run);

        expect(SeedCategory::pluck('name')->all())->toBe(['a']);

        return $run;
    }, BatchRunStatus::Completed],
    'queued approve' => [function () {
        $generator = reviewStagingGenerator();
        $run = $generator->stageQueued()->fresh();
        $generator->commit($run);

        expect(SeedCategory::pluck('name')->all())->toBe(['a']);

        return $run;
    }, BatchRunStatus::Completed],
    'approve whose handler throws' => [function () {
        $generator = reviewStagingGenerator(destination: Handle::using(ThrowingRowHandler::class));
        $run = $generator->stageInline();
        $generator->commit($run);

        expect($run->fresh()->failed)->toBe(1);

        return $run;
    }, BatchRunStatus::Completed],
    'approve that throws' => [function () {
        $generator = reviewStagingGenerator();
        $run = $generator->stageInline();
        SolarisStagedRecord::retrieved(fn () => throw new RuntimeException('database down'));

        expect(fn () => $generator->commit($run))->toThrow(RuntimeException::class, 'database down');

        return $run;
    }, BatchRunStatus::Failed],
    'discard' => [function () {
        $generator = reviewStagingGenerator();
        $run = $generator->stageInline();
        $generator->discard($run);

        return $run;
    }, BatchRunStatus::Discarded],
    'inline staging where every row errors' => [function () {
        AiGenerator::fakeError('no credits');

        expect(fn () => reviewStagingGenerator()->stageInline())->toThrow(Exception::class, 'no credits');

        return SolarisBatchRun::sole();
    }, BatchRunStatus::Failed],
    'queued staging where every row errors' => [function () {
        AiGenerator::fakeError('no credits');

        return reviewStagingGenerator()->stageQueued();
    }, BatchRunStatus::Failed],
    'inline staging without records' => [function () {
        AiGenerator::fake(['records' => [], 'failed' => []]);

        return reviewStagingGenerator()->stageInline();
    }, BatchRunStatus::Completed],
    'queued staging without records' => [function () {
        AiGenerator::fake(['records' => [], 'failed' => []]);

        return reviewStagingGenerator()->stageQueued();
    }, BatchRunStatus::Completed],
]);

it('keeps them while Staging and Staged', function () {
    Bus::fake();
    $staging = reviewStagingGenerator()->stageQueued();

    expect($staging->fresh()->status)->toBe(BatchRunStatus::Staging)
        ->and(AiGenerator::stagedFiles($staging->fresh())[0]->content())->toBe(JPEG_CONTENTS);

    $generator = reviewStagingGenerator();
    $run = $generator->stageInline();
    $row = $run->stagedRecords()->sole();
    $row->addDraftComment('Change it');
    AiGenerator::fake(['records' => [['_row' => $row->id, 'name' => 'b']], 'failed' => []]);
    $generator->refine($run);

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($row->fresh()->proposed)->toBe(['name' => 'b'])
        ->and($run->fresh()->meta)->toHaveKey(ReviewFiles::META)
        ->and(AiGenerator::stagedFiles($run->fresh())[0]->content())->toBe(JPEG_CONTENTS);
});

it("never deletes the app's own file", function (string $close) {
    Storage::fake('app')->put('photos/a.jpg', JPEG_CONTENTS);
    $generator = reviewStagingGenerator(files: [new StoredImage('photos/a.jpg', 'app'), reviewStagingPhoto()]);
    $run = $generator->stageInline();

    expect(AiGenerator::stagedFiles($run))->toHaveCount(2);

    $generator->{$close}($run);

    expectReviewFilesGone($run);
    expect(Storage::disk('app')->exists('photos/a.jpg'))->toBeTrue();
})->with(['commit', 'discard']);

it('ignores a changed path', function (mixed $directory) {
    Exceptions::fake();
    $disk = Storage::disk(reviewStagingDisk());
    $disk->put('mine.txt', 'keep');
    $run = reviewStagingGenerator()->stageInline();
    $run->update(['meta' => [...$run->meta, ReviewFiles::META => ['disk' => reviewStagingDisk(), 'directory' => $directory]]]);
    $before = $disk->allFiles();

    expect((new ReviewFiles)->delete($run))->toBeFalse()
        ->and($disk->allFiles())->toBe($before);
    Exceptions::assertReported(RuntimeException::class);
})->with(['../', '..', 'solaris-reviews/../..', '', '/', null, [['x']]]);

it('deletes nothing for a run id that is no UUID', function (string $id) {
    Exceptions::fake();
    $disk = Storage::disk(reviewStagingDisk());
    $disk->put('solaris-reviews/other-run/1-a.jpg', 'keep');

    $run = new SolarisBatchRun;
    $run->id = $id;
    $run->meta = [ReviewFiles::META => ['disk' => reviewStagingDisk(), 'directory' => 'solaris-reviews']];

    expect((new ReviewFiles)->delete($run))->toBeFalse()
        ->and($disk->exists('solaris-reviews/other-run/1-a.jpg'))->toBeTrue();
})->with(['', '.', '..', 'other-run']);

it('stores nothing in a directory it would not delete from', function (string $directory) {
    config()->set('filament-solaris.batch_tracking.review.files.directory', $directory);

    expect(fn () => reviewStagingGenerator()->stageInline())->toThrow(InvalidArgumentException::class, 'review.files.directory');

    expect(reviewStagingFiles())->toBe([])
        ->and(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Failed);
})->with(['', '../elsewhere']);

it('stores nothing without a disk name', function () {
    Storage::fake('default-disk');
    config()->set('filesystems.default', 'default-disk');
    config()->set('filament-solaris.batch_tracking.review.files.disk', '');

    expect(fn () => reviewStagingGenerator()->stageInline())->toThrow(InvalidArgumentException::class, 'review.files.disk');

    expect(Storage::disk('default-disk')->allFiles())->toBe([])
        ->and(SolarisBatchRun::sole()->meta)->not->toHaveKey(ReviewFiles::META);
});

it('counts a folder that is already gone as deleted', function () {
    $run = reviewStagingGenerator()->stageInline();
    $disk = Storage::disk(reviewStagingDisk());
    $disk->deleteDirectory(reviewStagingFolder($run));

    // Some disks answer false for a folder that is not there.
    $strict = Mockery::mock($disk);
    $strict->shouldReceive('deleteDirectory')->andReturnFalse();
    Storage::set(reviewStagingDisk(), $strict);

    expect((new ReviewFiles)->delete($run))->toBeTrue();
});

it('uses the disk the files were stored on', function () {
    $stored = reviewStagingDisk();
    $generator = reviewStagingGenerator();
    $run = $generator->stageInline();

    $other = Storage::fake('other-disk');
    $other->put("elsewhere/{$run->id}/1-a.jpg", 'keep');
    config()->set('filament-solaris.batch_tracking.review.files', ['disk' => 'other-disk', 'directory' => 'elsewhere']);

    $generator->discard($run);

    expect(Storage::disk($stored)->allFiles())->toBe([])
        ->and($other->allFiles())->toHaveCount(1);
});

it('does not break an approve when a delete fails', function () {
    $generator = reviewStagingGenerator();
    $run = $generator->stageInline();
    Exceptions::fake();
    $disk = breakReviewDiskDeletes();

    $generator->commit($run);

    $run = $run->fresh();
    expect($run->status)->toBe(BatchRunStatus::Completed)
        ->and(SeedCategory::pluck('name')->all())->toBe(['a'])
        ->and($run->meta)->toHaveKey(ReviewFiles::META)
        ->and(AiGenerator::stagedFiles($run))->toBe([])
        ->and($disk->directoryExists(reviewStagingFolder($run)))->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getPrevious()?->getMessage() === 'disk down'
        && str_contains($e->getMessage(), 'disk ['.reviewStagingDisk().'], folder ['.reviewStagingFolder($run).']'));

    Storage::set(reviewStagingDisk(), $disk);
    $this->travel(10)->days();
    $this->artisan('solaris:prune-batches', ['--days' => 7, '--force' => true])->assertSuccessful();

    expect($disk->directoryExists(reviewStagingFolder($run)))->toBeFalse()
        ->and(SolarisBatchRun::count())->toBe(0);
});

it('does not break a discard when a delete fails', function () {
    $generator = reviewStagingGenerator();
    $run = $generator->stageInline();
    Exceptions::fake();
    breakReviewDiskDeletes();

    $generator->discard($run);

    expect($run->fresh()->status)->toBe(BatchRunStatus::Discarded)
        ->and($run->stagedRecords()->count())->toBe(0)
        ->and($run->fresh()->meta)->toHaveKey(ReviewFiles::META);
});

it('deletes the folder of a run whose config cannot be read', function () {
    $run = reviewStagingGenerator()->stageInline();
    $meta = $run->meta;
    $meta['review']['config'] = 'garbage';
    $run->update(['meta' => $meta]);

    $run->markCompleted();

    expect(reviewStagingFiles())->toBe([])
        ->and($run->fresh()->meta)->not->toHaveKey(ReviewFiles::META)
        ->and($run->fresh()->meta['review']['config'])->toBe('garbage');
});

it('keeps what another process wrote to meta meanwhile', function () {
    $run = reviewStagingGenerator()->stageInline();
    SolarisBatchRun::query()->whereKey($run->id)->update(['meta->review_record' => 'record:x|1']);

    $run->markCompleted();

    expect($run->meta['review_record'])->toBe('record:x|1')
        ->and($run->fresh()->meta['review_record'])->toBe('record:x|1');
    expectReviewFilesGone($run);
});

it('keeps a closed run readable for its reviewers', function (string $close) {
    $colleague = NotifiableUser::create(['name' => 'C', 'email' => 'colleague@x.test', 'password' => 'x']);
    $stranger = NotifiableUser::create(['name' => 'S', 'email' => 'stranger@x.test', 'password' => 'x']);
    $generator = reviewStagingGenerator()->reviewUsing(RecordingStagedRunConfigurator::class);
    $run = $generator->stageInline();
    RecordingStagedRunConfigurator::$reviewers = [$run->user_id, (string) $colleague->id];

    $generator->{$close}($run);

    // The instance that closed it (with a cached config) and a new one.
    foreach ([$run, $run->fresh()] as $closed) {
        expect($closed->canReview($closed->getUser()))->toBeTrue()
            ->and($closed->canReview($colleague))->toBeTrue()
            ->and($closed->canReview($stranger))->toBeFalse()
            ->and(AiGenerator::stagedFiles($closed))->toBe([]);
    }
})->with(['commit', 'discard']);

it('cleans a 0.5 run', function () {
    $generator = reviewStagingGenerator();
    $run = $generator->stageInline();

    // As 0.5 stored it: the contents in the config, nothing on a disk.
    putFilesInRunConfig($run, [reviewStagingPhoto()]);
    $run->update(['meta' => Arr::except($run->meta, ReviewFiles::META)]);

    expect(AiGenerator::stagedFiles($run)[0])->toBeInstanceOf(Base64Image::class);

    $generator->discard($run);

    expect(Crypt::decrypt($run->fresh()->meta['review']['config'])->attachments)->toBe([]);
});

it('keeps the files until an outer transaction commits', function (string $close) {
    $generator = reviewStagingGenerator();
    $run = $generator->stageInline();

    DB::beginTransaction();
    $generator->{$close}($run->fresh());
    DB::rollBack();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->fresh()->meta)->toHaveKey(ReviewFiles::META)
        ->and(AiGenerator::stagedFiles($run->fresh())[0]->content())->toBe(JPEG_CONTENTS);

    DB::transaction(function () use ($generator, $close, $run) {
        $generator->{$close}($run->fresh());

        expect(reviewStagingFiles())->toHaveCount(1);
    });

    expectReviewFilesGone($run);
})->with(['commit', 'discard']);

// ── Staging in a transaction that is rolled back ─────────────

it('leaves no file behind when the transaction around a staging rolls back', function (string $method) {
    expect(fn () => DB::transaction(function () use ($method) {
        reviewStagingGenerator()->{$method}();
        expect(reviewStagingFiles())->toHaveCount(1);

        throw new RuntimeException('app error');
    }))->toThrow(RuntimeException::class, 'app error');

    expect(SolarisBatchRun::count())->toBe(0)
        ->and(reviewStagingFiles())->toBe([]);
})->with('staging');

it('leaves no file behind when the staging itself fails in a transaction', function () {
    AiGenerator::fakeError('no credits');

    expect(fn () => DB::transaction(fn () => reviewStagingGenerator()->stageInline()))->toThrow(Exception::class, 'no credits');

    expect(SolarisBatchRun::count())->toBe(0)
        ->and(reviewStagingFiles())->toBe([]);
});

it('keeps the files of a run staged in a transaction that commits', function () {
    $run = DB::transaction(function () {
        $run = reviewStagingGenerator()->stageInline();

        // Another part of the app gives up on its own savepoint.
        DB::beginTransaction();
        DB::rollBack();

        return $run;
    });

    // A later rollback has nothing to do with it either.
    DB::beginTransaction();
    DB::rollBack();

    expect($run->fresh()->meta)->toHaveKey(ReviewFiles::META)
        ->and(AiGenerator::stagedFiles($run->fresh())[0]->content())->toBe(JPEG_CONTENTS);
});

it('keeps the files when a transaction on another connection rolls back', function () {
    config()->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

    DB::connection('other')->beginTransaction();
    $run = reviewStagingGenerator()->stageInline();
    DB::connection('other')->rollBack();

    expect(AiGenerator::stagedFiles($run->fresh())[0]->content())->toBe(JPEG_CONTENTS);
});

// ── Reviews opened on 0.5 ────────────────────────────────────

/** A run as 0.5 staged it, with a commented row: the contents in its config, nothing on a disk. */
function reviewStagedOnOldVersion(): SolarisBatchRun
{
    $run = reviewStagingGenerator(files: [])->stageInline();
    putFilesInRunConfig($run, [reviewStagingPhoto()]);
    reviewStagingComment($run);

    return $run->fresh();
}

function reviewStagingComment(SolarisBatchRun $run): void
{
    $run->stagedRecords()->sole()->addDraftComment('Change it');
    AiGenerator::fake(['records' => [], 'failed' => []]);
}

dataset('refining generators', [
    // The action rebuilds its generator without the files.
    'overlay' => [fn (SolarisBatchRun $run): AiGenerator => reviewStagingGenerator(files: [])],
    'page' => [fn (SolarisBatchRun $run): AiGenerator => AiGenerator::fromStagedRun($run)->forUser($run->getUser())],
]);

it('moves the files of a 0.5 review to the disk before its first comment is sent', function (Closure $generator) {
    $run = reviewStagedOnOldVersion();
    $base64 = base64_encode(JPEG_CONTENTS);

    $generator($run)->refine($run);

    $messages = DB::table('agent_conversation_messages')->pluck('attachments')->implode('');
    expect($messages)->toContain('stored-image')->not->toContain($base64);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->attachments->first() instanceof StoredImage);

    // The instance the caller holds, and the database.
    foreach ([$run, $run->fresh()] as $moved) {
        expect($moved->meta)->toHaveKey(ReviewFiles::META)
            ->and(serialize(Crypt::decrypt($moved->meta['review']['config'])))->not->toContain($base64)
            ->and(AiGenerator::stagedFiles($moved)[0])->toBeInstanceOf(StoredImage::class)
            ->and(AiGenerator::stagedFiles($moved)[0]->name())->toBe('page.jpg');
    }

    $this->actingAs($run->getUser());
    expect($this->get(ReviewFile::url($run, 0, 'web'))->assertOk()->getContent())->toBe(JPEG_CONTENTS);

    // A second turn finds them there.
    $stored = reviewStagingFiles();
    reviewStagingComment($run);
    $generator($run->fresh())->refine($run->fresh());
    expect(reviewStagingFiles())->toBe($stored)->toHaveCount(1);

    $generator($run->fresh())->discard($run->fresh());
    expectReviewFilesGone($run);
})->with('refining generators');

it('does not move the files twice for an instance loaded before', function () {
    $run = reviewStagedOnOldVersion();
    $stale = $run->fresh();
    reviewStagingGenerator(files: [])->refine($run);

    reviewStagingComment($run);
    reviewStagingGenerator(files: [])->refine($stale);

    expect(reviewStagingFiles())->toHaveCount(1)
        ->and($stale->fresh()->meta['staging']['turn'])->toBe(2);
});

it('sends nothing and keeps the config when the files of a 0.5 review cannot be stored', function () {
    $run = reviewStagedOnOldVersion();
    $config = $run->meta['review']['config'];
    $disk = Storage::disk(reviewStagingDisk());
    // Stored by another tab at the same time: not this turn's to delete.
    $disk->put(reviewStagingFolder($run).'/1-other.jpg', 'keep');
    $broken = Mockery::mock($disk);
    $broken->shouldReceive('put')->andThrow(new RuntimeException('disk full'));
    Storage::set(reviewStagingDisk(), $broken);

    expect(fn () => reviewStagingGenerator(files: [])->refine($run))->toThrow(RuntimeException::class, 'disk full');

    AiGenerator::assertNotCalled();
    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->fresh()->meta['review']['config'])->toBe($config)
        ->and($disk->allFiles())->toBe([reviewStagingFolder($run).'/1-other.jpg'])
        ->and($run->stagedRecords()->sole()->draft_comment)->toBe('Change it');
});

it('deletes what it moved when the review was closed meanwhile', function () {
    $run = reviewStagedOnOldVersion();
    $config = $run->meta['review']['config'];
    $disk = Storage::disk(reviewStagingDisk());
    $slow = Mockery::mock($disk);
    $slow->shouldReceive('put')->andReturnUsing(function (...$arguments) use ($disk, $run) {
        SolarisBatchRun::query()->whereKey($run->id)->update(['status' => BatchRunStatus::Discarded]);

        return $disk->put(...$arguments);
    });
    Storage::set(reviewStagingDisk(), $slow);

    expect(fn () => reviewStagingGenerator(files: [])->refine($run))->toThrow(StagedRunException::class);

    AiGenerator::assertNotCalled();
    expect($disk->allFiles())->toBe([])
        ->and($run->status)->toBe(BatchRunStatus::Discarded)
        ->and($run->fresh()->meta['review']['config'])->toBe($config);
});

it('deletes the moved files when an instance loaded before closes the run', function () {
    $run = reviewStagedOnOldVersion();
    $stale = $run->fresh();
    reviewStagingGenerator(files: [])->refine($run);

    reviewStagingGenerator()->discard($stale);

    expectReviewFilesGone($run);
});

// ── A queued staging that died ───────────────────────────────

/** A run in `Staging` whose jobs were dispatched but not run, last active 10 days ago; and its first job. */
function reviewStagingIdleRun(?AiGenerator $generator = null): array
{
    Bus::fake();
    $run = ($generator ?? reviewStagingGenerator())->stageQueued()->fresh();
    SolarisBatchRun::query()->whereKey($run->id)->toBase()->update(['updated_at' => now()->subDays(10)]);

    return [$run, Bus::dispatchedBatches()[0]->jobs->first()];
}

function pruneIdleReviews(): void
{
    test()->artisan('solaris:prune-batches', ['--staged-days' => 7, '--force' => true])->assertSuccessful();
}

it('counts a finished staging job as activity, whatever its outcome', function (Closure $prepare, bool $throws) {
    $generator = $prepare();
    [$run, $job] = reviewStagingIdleRun($generator);
    // Written by another process since the job loaded the run.
    SolarisStagedRecord::creating(fn () => SolarisBatchRun::query()->whereKey($run->id)->toBase()->update(['meta->review_record' => 'record:x|1']));

    $throws
        ? expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'configurator broke')
        : $job->handle();

    pruneIdleReviews();

    $after = $run->fresh();
    expect($after->status)->toBe(BatchRunStatus::Staging)
        ->and($after->updated_at->isToday())->toBeTrue()
        ->and($after->meta['review_record'] ?? null)->toBe($after->stagedRecords()->exists() ? 'record:x|1' : null)
        ->and(AiGenerator::stagedFiles($after)[0]->content())->toBe(JPEG_CONTENTS);
})->with([
    'rows staged' => [fn () => reviewStagingGenerator(), false],
    'rows failed' => [function () {
        AiGenerator::fakeError('no credits');

        return reviewStagingGenerator();
    }, false],
    'no records' => [function () {
        AiGenerator::fake(['records' => [], 'failed' => []]);

        return reviewStagingGenerator();
    }, false],
    'the job throws' => [function () {
        RecordingStagedRunConfigurator::$configure = fn () => throw new RuntimeException('configurator broke');

        return reviewStagingGenerator()->reviewUsing(RecordingStagedRunConfigurator::class);
    }, true],
]);

it('does not touch a run that was closed while its staging job worked', function () {
    [$run, $job] = reviewStagingIdleRun();
    SolarisStagedRecord::creating(fn () => SolarisBatchRun::query()->whereKey($run->id)->toBase()->update(['status' => BatchRunStatus::Failed->value]));

    $job->handle();

    expect($run->fresh()->updated_at->isToday())->toBeFalse();
});

it('leaves nothing behind when a staging job starts after its run was pruned', function () {
    [$run, $job] = reviewStagingIdleRun();

    pruneIdleReviews();
    expect(SolarisBatchRun::count())->toBe(0)
        ->and(reviewStagingFiles())->toBe([]);

    expect($job)->toBeInstanceOf(ProcessChunkJob::class);
    $job->handle();
    (new FinalizeRun($run->id, $run->action_name))->handle();

    AiGenerator::assertNotCalled();
    expect(SolarisBatchRun::count())->toBe(0)
        ->and(SolarisStagedRecord::count())->toBe(0)
        ->and(SolarisBatchProblem::count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(reviewStagingFiles())->toBe([]);

    // As the queue does when the job itself failed, such as on a passed throttle window.
    $job->failed(new RuntimeException('too late'));

    expect(SolarisBatchProblem::count())->toBe(0);
});
