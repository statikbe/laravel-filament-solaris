<?php

use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;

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
