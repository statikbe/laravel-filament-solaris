<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;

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

function makeRun(BatchRunStatus $status, ?string $finishedAt): SolarisBatchRun
{
    return SolarisBatchRun::create([
        'action_name' => 'x',
        'status' => $status,
        'finished_at' => $finishedAt,
    ]);
}

it('prunes terminal runs older than the window and cascades their problems', function () {
    $old = makeRun(BatchRunStatus::Completed, now()->subDays(40)->toDateTimeString());
    SolarisBatchProblem::create(['batch_run_id' => $old->id, 'type' => 'failure', 'reason' => 'boom']);
    $recent = makeRun(BatchRunStatus::Completed, now()->subDays(5)->toDateTimeString());
    $running = makeRun(BatchRunStatus::Processing, null);

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])
        ->assertSuccessful();

    expect(SolarisBatchRun::whereKey($old->id)->exists())->toBeFalse()
        ->and(SolarisBatchProblem::count())->toBe(0)
        ->and(SolarisBatchRun::whereKey($recent->id)->exists())->toBeTrue()
        ->and(SolarisBatchRun::whereKey($running->id)->exists())->toBeTrue();
});

it('fails without a retention window and deletes nothing', function () {
    makeRun(BatchRunStatus::Completed, now()->subDays(40)->toDateTimeString());

    $this->artisan('solaris:prune-batches', ['--force' => true])
        ->assertFailed();

    expect(SolarisBatchRun::count())->toBe(1);
});

it('uses the configured prune_after_days when --days is omitted', function () {
    config()->set('filament-solaris.batch_tracking.database.pruning.after_days', 30);
    $old = makeRun(BatchRunStatus::Completed, now()->subDays(40)->toDateTimeString());

    $this->artisan('solaris:prune-batches', ['--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::whereKey($old->id)->exists())->toBeFalse();
});

it('prunes across multiple chunks', function () {
    config()->set('filament-solaris.batch_tracking.database.pruning.chunk', 5);
    foreach (range(1, 12) as $i) {
        makeRun(BatchRunStatus::Failed, now()->subDays(40)->toDateTimeString());
    }

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::count())->toBe(0);
});

function makeStagedRun(int $idleDays): SolarisBatchRun
{
    $run = makeRun(BatchRunStatus::Staged, null);
    $run->stagedRecords()->create(['position' => 0, 'proposed' => ['name' => 'x']]);
    SolarisBatchRun::whereKey($run->id)->toBase()->update(['updated_at' => now()->subDays($idleDays)]);

    return $run;
}

it('prunes discarded runs like completed and failed ones', function () {
    $old = makeRun(BatchRunStatus::Discarded, now()->subDays(40)->toDateTimeString());
    $recent = makeRun(BatchRunStatus::Discarded, now()->subDays(5)->toDateTimeString());

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::whereKey($old->id)->exists())->toBeFalse()
        ->and(SolarisBatchRun::whereKey($recent->id)->exists())->toBeTrue();
});

it('never prunes staged runs without a staged window', function () {
    $staged = makeStagedRun(400);

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::whereKey($staged->id)->exists())->toBeTrue()
        ->and(SolarisStagedRecord::count())->toBe(1);
});

it('prunes staged runs idle longer than --staged-days and cascades their rows', function () {
    $abandoned = makeStagedRun(10);
    $active = makeStagedRun(2);
    $completed = makeRun(BatchRunStatus::Completed, now()->subDays(40)->toDateTimeString());

    $this->artisan('solaris:prune-batches', ['--staged-days' => 7, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::whereKey($abandoned->id)->exists())->toBeFalse()
        ->and(SolarisBatchRun::whereKey($active->id)->exists())->toBeTrue()
        ->and(SolarisStagedRecord::pluck('batch_run_id')->all())->toBe([$active->id])
        // only the staged window was given: terminal runs are left alone
        ->and(SolarisBatchRun::whereKey($completed->id)->exists())->toBeTrue();
});

it('uses the configured staged_after_days next to after_days', function () {
    config()->set('filament-solaris.batch_tracking.database.pruning.after_days', 30);
    config()->set('filament-solaris.batch_tracking.database.pruning.staged_after_days', 7);
    makeStagedRun(10);
    makeRun(BatchRunStatus::Completed, now()->subDays(40)->toDateTimeString());
    $processing = makeRun(BatchRunStatus::Processing, null);
    SolarisBatchRun::whereKey($processing->id)->toBase()->update(['updated_at' => now()->subDays(400)]);

    $this->artisan('solaris:prune-batches', ['--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::pluck('id')->all())->toBe([$processing->id]);
});

it('ignores pending runs in both windows', function () {
    $pending = makeRun(BatchRunStatus::Pending, now()->subDays(40)->toDateTimeString());
    SolarisBatchRun::whereKey($pending->id)->toBase()->update(['updated_at' => now()->subDays(40)]);

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--staged-days' => 7, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::whereKey($pending->id)->exists())->toBeTrue();
});

it('never prunes a run that is still staging on the queue', function () {
    $staging = makeRun(BatchRunStatus::Staging, null);
    SolarisBatchRun::whereKey($staging->id)->update(['updated_at' => now()->subDays(40)->toDateTimeString()]);

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--staged-days' => 7, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::whereKey($staging->id)->exists())->toBeTrue();
});

/** Give the run a review file on the `reviews` disk; returns its folder. */
function giveReviewFile(SolarisBatchRun $run): string
{
    SolarisBatchRun::whereKey($run->id)->toBase()->update(['meta' => json_encode([ReviewFiles::META => ['disk' => 'reviews', 'directory' => 'solaris-reviews']])]);
    Storage::disk('reviews')->put("solaris-reviews/{$run->id}/1-a.jpg", 'x');

    return "solaris-reviews/{$run->id}";
}

it('deletes the review files of the runs it prunes and no others', function () {
    $disk = Storage::fake('reviews');
    config()->set('filament-solaris.batch_tracking.database.pruning.chunk', 2);

    $pruned = $kept = [];
    foreach (range(1, 3) as $i) {
        $pruned[] = giveReviewFile(makeRun(BatchRunStatus::Failed, now()->subDays(40)->toDateTimeString()));
        $pruned[] = giveReviewFile(makeStagedRun(10));
    }
    makeRun(BatchRunStatus::Completed, now()->subDays(40)->toDateTimeString());
    $kept[] = giveReviewFile(makeRun(BatchRunStatus::Failed, now()->subDays(5)->toDateTimeString()));
    $kept[] = giveReviewFile(makeStagedRun(2));
    $kept[] = giveReviewFile(makeRun(BatchRunStatus::Staging, null));

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--staged-days' => 7, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::count())->toBe(3)
        ->and($disk->directories('solaris-reviews'))->toEqualCanonicalizing($kept);
});

it('keeps a run whose review files cannot be deleted and prunes the others', function (int $chunk) {
    Exceptions::fake();
    config()->set('filament-solaris.batch_tracking.database.pruning.chunk', $chunk);
    $disk = Storage::fake('reviews');
    $broken = [];
    foreach (range(1, 3) as $i) {
        // The oldest ones, so they fill the first chunk.
        $broken[] = $run = makeRun(BatchRunStatus::Failed, now()->subDays(50)->toDateTimeString());
        giveReviewFile($run);
        SolarisBatchRun::whereKey($run->id)->update(['meta->review_files->disk' => 'no-such-disk']);
    }
    $brokenIds = array_column($broken, 'id');
    foreach (range(1, 3) as $i) {
        giveReviewFile(makeRun(BatchRunStatus::Failed, now()->subDays(40)->toDateTimeString()));
        makeRun(BatchRunStatus::Failed, now()->subDays(40)->toDateTimeString());
    }

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])
        ->expectsOutputToContain('Pruned 6 batch run(s).')
        ->expectsOutputToContain('Kept 3 run(s)')
        ->assertSuccessful();

    expect(SolarisBatchRun::pluck('id')->all())->toEqualCanonicalizing($brokenIds)
        ->and($broken[0]->fresh()->meta)->toHaveKey(ReviewFiles::META)
        ->and($disk->directories('solaris-reviews'))->toHaveCount(3);
    Exceptions::assertReportedCount(3);

    // The disk works again.
    config()->set('filesystems.disks.no-such-disk', config('filesystems.disks.reviews') ?? ['driver' => 'local', 'root' => $disk->path('')]);

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])
        ->doesntExpectOutputToContain('Kept')
        ->assertSuccessful();

    expect(SolarisBatchRun::count())->toBe(0)
        ->and($disk->directories('solaris-reviews'))->toBe([]);
})->with(['failures fill a chunk' => 2, 'one chunk' => 100]);

it('keeps a staged run that is used while others are pruned', function (array $change) {
    $disk = Storage::fake('reviews');
    $withFiles = [makeStagedRun(10), makeStagedRun(10)];
    foreach ($withFiles as $run) {
        giveReviewFile($run);
    }
    $plain = makeStagedRun(10);

    // While the first folder is deleted, someone uses the other runs.
    $deleted = null;
    $slow = Mockery::mock($disk);
    $slow->shouldReceive('deleteDirectory')->andReturnUsing(function (string $folder) use ($disk, $change, &$deleted) {
        $deleted ??= basename($folder);
        SolarisBatchRun::query()->whereKeyNot($deleted)->update($change);

        return $disk->deleteDirectory($folder);
    });
    Storage::set('reviews', $slow);

    $this->artisan('solaris:prune-batches', ['--staged-days' => 7, '--force' => true])->assertSuccessful();

    $used = $withFiles[0]->id === $deleted ? $withFiles[1] : $withFiles[0];

    expect(SolarisBatchRun::pluck('id')->all())->toEqualCanonicalizing([$used->id, $plain->id])
        ->and($disk->directories('solaris-reviews'))->toBe(["solaris-reviews/{$used->id}"])
        ->and($used->stagedRecords()->count())->toBe(1);
})->with([
    'commented on' => [fn () => ['updated_at' => now()]],
    'approved' => [fn () => ['status' => BatchRunStatus::Processing]],
]);

it('deletes the review files of a run deleted on its own', function () {
    $disk = Storage::fake('reviews');
    $run = makeStagedRun(1);
    giveReviewFile($run);
    $other = giveReviewFile(makeStagedRun(1));

    expect($run->fresh()->delete())->toBeTrue()
        ->and(SolarisBatchRun::whereKey($run->id)->exists())->toBeFalse()
        ->and($disk->directories('solaris-reviews'))->toBe([$other]);
});

it('keeps the review files of a run whose delete is rolled back', function () {
    $disk = Storage::fake('reviews');
    $run = makeStagedRun(1);
    $folder = giveReviewFile($run);

    DB::beginTransaction();
    $run->fresh()->delete();
    DB::rollBack();

    expect($run->fresh())->not->toBeNull()
        ->and($disk->directoryExists($folder))->toBeTrue();

    DB::transaction(fn () => $run->fresh()->delete());

    expect($disk->directoryExists($folder))->toBeFalse();
});

it('prunes a run with review files that stopped while it was worked on', function (BatchRunStatus $status) {
    $disk = Storage::fake('reviews');
    $idle = function (BatchRunStatus $status, int $days): SolarisBatchRun {
        $run = makeRun($status, null);
        SolarisBatchRun::whereKey($run->id)->toBase()->update(['updated_at' => now()->subDays($days)]);

        return $run;
    };

    $crashed = $idle($status, 10);
    giveReviewFile($crashed);
    $working = $idle($status, 2);
    giveReviewFile($working);
    $withoutFiles = $idle($status, 10);

    // The other window never takes them.
    $this->artisan('solaris:prune-batches', ['--days' => 1, '--force' => true])->assertSuccessful();
    expect(SolarisBatchRun::count())->toBe(3);

    $this->artisan('solaris:prune-batches', ['--staged-days' => 7, '--force' => true])->assertSuccessful();

    expect(SolarisBatchRun::pluck('id')->all())->toEqualCanonicalizing([$working->id, $withoutFiles->id])
        ->and($disk->directories('solaris-reviews'))->toBe(["solaris-reviews/{$working->id}"]);
})->with([BatchRunStatus::Processing, BatchRunStatus::Staging]);

it('counts a written chunk of a queued approve as activity', function () {
    $run = makeRun(BatchRunStatus::Processing, null);
    SolarisBatchRun::whereKey($run->id)->toBase()->update(['updated_at' => now()->subDays(10)]);

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(1, []));

    expect($run->fresh()->updated_at->isToday())->toBeTrue();
});
