<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchProgressed;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGeneratorFake::reset();
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug');
        $table->timestamps();
    });
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function failedRun(int $total): SolarisBatchRun
{
    return SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => $total]);
}

function failedConfig(string $runId, array $overrides = []): BatchRunConfig
{
    return new BatchRunConfig(...[...get_object_vars(makeRunConfig($runId)), ...$overrides]);
}

it('records every row of a failed batched job', function () {
    $run = failedRun(3);
    $rows = [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B'], ['_index' => 2, 'name' => 'C']];
    $job = new ProcessChunkJob(failedConfig($run->id), 'p', $rows);

    $job->failed(new RuntimeException('boom'));

    $problems = SolarisBatchProblem::where('batch_run_id', $run->id)->orderBy('identifier')->get();
    expect($run->refresh()->failed)->toBe(3)
        ->and($problems->pluck('reason')->unique()->all())->toBe(['job failed: boom'])
        ->and($problems->pluck('identifier')->all())->toBe(['0', '1', '2'])
        ->and($problems[1]->input)->toBe($rows[1]);
});

it('uses the descriptor key as identifier for a keyed batched job', function () {
    $run = failedRun(2);
    $job = new ProcessChunkJob(failedConfig($run->id, ['identifierKey' => 'id', 'writeTerminal' => 'update']), 'p', [['id' => 41], ['id' => 42]]);

    $job->failed(new RuntimeException('boom'));

    expect(SolarisBatchProblem::where('batch_run_id', $run->id)->orderBy('identifier')->pluck('identifier')->all())->toBe(['41', '42']);
});

it('uses run-wide identifiers for a failed per-row job', function () {
    $run = failedRun(10);
    $job = new ProcessChunkJob(failedConfig($run->id, ['onePerCall' => true]), 'p', [['_index' => 0, 'name' => 'A']], chunkOffset: 7);

    $job->failed(new RuntimeException('boom'));

    expect(SolarisBatchProblem::where('batch_run_id', $run->id)->pluck('identifier')->all())->toBe(['7'])
        ->and($run->refresh()->failed)->toBe(1);
});

it('records one run-level failure for a from-scratch job', function () {
    $run = failedRun(1);
    $job = new ProcessChunkJob(failedConfig($run->id), 'p', []);

    $job->failed(new RuntimeException('boom'));

    $problem = SolarisBatchProblem::where('batch_run_id', $run->id)->sole();
    expect($problem->identifier)->toBeNull()
        ->and($problem->reason)->toBe('job failed: boom')
        ->and($problem->input)->toBeNull()
        ->and($run->refresh()->failed)->toBe(1);
});

it('records the re-run guard failure per row', function () {
    $run = failedRun(2);
    $config = failedConfig($run->id, ['throttlePerMinute' => 10]);
    $job = new ProcessChunkJob($config, 'p', [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']]);
    Cache::put('solaris:job:'.$job->markerId().':writing', true, 60);
    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);

    try {
        $job->handle();
        $this->fail('expected the re-run guard to throw');
    } catch (RuntimeException $e) {
        $job->failed($e);
    }

    expect(SeedCategory::count())->toBe(0)
        ->and($run->refresh()->failed)->toBe(2)
        ->and(SolarisBatchProblem::where('batch_run_id', $run->id)->pluck('reason')->unique()->all())
        ->toBe(['job failed: Solaris job interrupted after writing started; not re-run to avoid duplicate writes.']);
});

it('keeps totals adding up when a job fails', function () {
    $run = failedRun(5);
    $run->update(['succeeded' => 2]);
    $job = new ProcessChunkJob(failedConfig($run->id), 'p', [['_index' => 0], ['_index' => 1], ['_index' => 2]]);

    $job->failed(new RuntimeException('boom'));

    $run->refresh();
    expect($run->succeeded + $run->failed + $run->discarded)->toBe(5);
});

it('never throws from failed()', function () {
    Exceptions::fake();
    Schema::dropIfExists('solaris_batch_problems');
    $job = new ProcessChunkJob(failedConfig('missing'), 'p', [['_index' => 0]]);

    $job->failed(new RuntimeException('boom'));

    Exceptions::assertReported(QueryException::class);
});

it('does not record rows twice when a listener throws after the outcome was recorded', function () {
    Exceptions::fake();
    $run = failedRun(1);
    Event::listen(SolarisBatchProgressed::class, fn () => throw new RuntimeException('listener boom'));
    $job = new ProcessChunkJob(failedConfig($run->id), 'p', [['_index' => 0, 'name' => 'A']]);
    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);

    $job->handle();
    $job->failed(new RuntimeException('late'));

    $run->refresh();
    expect($run->succeeded)->toBe(1)
        ->and($run->failed)->toBe(0)
        ->and(SolarisBatchProblem::count())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'listener boom');
});

it('does not record rows again from a fresh instance after the outcome was recorded', function () {
    $run = failedRun(1);
    $job = new ProcessChunkJob(failedConfig($run->id), 'p', [['_index' => 0, 'name' => 'A']]);
    $copy = unserialize(serialize($job));
    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);

    $job->handle();
    $copy->failed(new RuntimeException('x'));

    $run->refresh();
    expect($run->succeeded)->toBe(1)->and($run->failed)->toBe(0);
});

it('never throws from failed() when the cache is unreachable', function () {
    Exceptions::fake();
    $job = new ProcessChunkJob(failedConfig('run-x'), 'p', [['_index' => 0]]);
    Cache::shouldReceive('has')->andThrow(new RuntimeException('cache down'));

    $job->failed(new RuntimeException('boom'));

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'cache down');
});

it('records the rows of a job that throws inside handle() before rethrowing', function () {
    $run = failedRun(2);
    // No write-back destination: building the terminal throws inside handle(), outside the AI call.
    $job = new ProcessChunkJob(failedConfig($run->id, ['writeTerminal' => null]), 'p', [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']]);

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'ProcessChunkJob requires a model class + write terminal for write-back.');
    expect($run->refresh()->failed)->toBe(2);

    // Laravel's failed() afterwards does not count them again.
    $job->failed(new RuntimeException('late'));

    expect($run->refresh()->failed)->toBe(2);
});
