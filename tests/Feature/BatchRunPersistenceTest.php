<?php

use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\DiscardedOutput;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\HookError;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();   // drop any table leaked by an earlier test (idempotent)
        $migration->up();
    }
});

afterEach(function () {
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

it('auto-generates a uuid id and casts status + counts', function () {
    $run = SolarisBatchRun::create(['action_name' => 'import', 'status' => BatchRunStatus::Processing, 'total' => 5]);

    expect($run->id)->toBeString()->toHaveLength(36)
        ->and($run->status)->toBe(BatchRunStatus::Processing)
        ->and($run->succeeded)->toBe(0)
        ->and($run->failed)->toBe(0)
        ->and($run->discarded)->toBe(0);
});

it('marks a run completed with finished_at', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing]);
    $run->markCompleted();

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->finished_at)->not->toBeNull();
});

it('separates failure and discard problems via type scopes', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '2', 'reason' => 'bad', 'input' => ['name' => 'C']]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'discard', 'identifier' => '99', 'reason' => 'unmatched', 'input' => ['_index' => 99]]);

    expect($run->problems()->count())->toBe(2)
        ->and($run->failures()->count())->toBe(1)
        ->and($run->discards()->count())->toBe(1)
        ->and($run->failures()->first()->input)->toBe(['name' => 'C']);
});

it('persists failures and discards as typed problem rows with atomic counts', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing]);
    $sink = new DatabaseBatchSink($run->id);

    $sink->record(new BatchOutcome(
        2,
        [new FailedRecord(5, 'write error: boom', ['name' => 'E'])],
        [new DiscardedOutput('unmatched', ['_index' => 99, 'name' => 'ghost'], 'unmatched id 99')],
    ));
    $sink->record(new BatchOutcome(1, [], []));

    $run->refresh();
    expect($run->succeeded)->toBe(3)
        ->and($run->failed)->toBe(1)
        ->and($run->discarded)->toBe(1)
        ->and($run->failures()->count())->toBe(1)
        ->and($run->failures()->first()->identifier)->toBe('5')
        ->and($run->failures()->first()->input)->toBe(['name' => 'E'])
        ->and($run->discards()->count())->toBe(1)
        ->and($run->discards()->first()->identifier)->toBe('99')
        ->and($run->discards()->first()->input)->toBe(['_index' => 99, 'name' => 'ghost']);
});

it('cascade-deletes problems when their run is deleted', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Completed]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'reason' => 'boom']);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'discard', 'reason' => 'dropped']);

    $run->delete();

    expect(SolarisBatchProblem::where('batch_run_id', $run->id)->count())->toBe(0);
});

it('cascades on a bulk whereKey delete too', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Completed]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'reason' => 'boom']);

    SolarisBatchRun::whereKey($run->id)->delete();

    expect(SolarisBatchProblem::count())->toBe(0);
});

it('persists hook errors as hook_error problem rows without incrementing counters', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing]);

    (new DatabaseBatchSink($run->id))->record(
        new BatchOutcome(2, [], [], [new HookError(0, 'row hook error: x', ['a' => 1])])
    );

    $problem = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->sole();
    $run->refresh();

    expect($problem->type)->toBe('hook_error')
        ->and($problem->identifier)->toBe('0')
        ->and($problem->reason)->toBe('row hook error: x')
        ->and($run->succeeded)->toBe(2)
        ->and($run->failed)->toBe(0)
        ->and($run->discarded)->toBe(0);
});

it('encodes a model hook error input to its key', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing]);
    $model = new SeedCategory;
    $model->id = 7;

    (new DatabaseBatchSink($run->id))->record(
        new BatchOutcome(1, [], [], [new HookError(7, 'boom', $model)])
    );

    $problem = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->sole();

    expect(json_decode($problem->getRawOriginal('input'), true))->toBe(['id' => 7]);
});
