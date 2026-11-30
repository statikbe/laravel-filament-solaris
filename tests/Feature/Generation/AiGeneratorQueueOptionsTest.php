<?php

use Illuminate\Bus\Batch;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });

    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function queueOptionsGenerator(): AiGenerator
{
    return AiGenerator::make()
        ->eventSource('q-opts')
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records());
}

/** @return array{0: PendingBatch, 1: array<int, ProcessChunkJob>} */
function queueOptionsBatch(): array
{
    $found = null;
    Bus::assertBatched(function ($batch) use (&$found): bool {
        $found = $batch;

        return true;
    });

    return [$found, $found->jobs->all()];
}

it('puts the batch and every job on the chosen queue and connection', function () {
    Bus::fake();

    queueOptionsGenerator()->runQueued(Queued::on('ai')->connection('redis'));

    [$batch, $jobs] = queueOptionsBatch();

    expect($batch->queue())->toBe('ai')
        ->and($batch->connection())->toBe('redis')
        ->and($jobs)->not->toBeEmpty()
        ->and($jobs[0]->queue)->toBe('ai')
        ->and($jobs[0]->connection)->toBe('redis')
        ->and($jobs[0]->config->queue)->toBe('ai')
        ->and($jobs[0]->config->connection)->toBe('redis');
});

it('dispatches FinalizeRun on the same queue and connection', function () {
    Bus::fake();

    $run = queueOptionsGenerator()->runQueued(Queued::make()->queue('ai')->connection('redis'));

    [$batch] = queueOptionsBatch();

    $fake = Mockery::mock(Batch::class);
    $fake->shouldReceive('cancelled')->andReturn(false);
    $fake->shouldReceive('hasFailures')->andReturn(false);

    foreach ($batch->finallyCallbacks() as $callback) {
        $callback($fake);
    }

    Bus::assertDispatched(FinalizeRun::class, fn (FinalizeRun $job) => $job->runId === $run->id
        && $job->queue === 'ai' && $job->connection === 'redis');
});

it('falls back to the config queue and connection', function () {
    Bus::fake();
    config()->set('filament-solaris.batch_tracking.queue.name', 'cfg-queue');
    config()->set('filament-solaris.batch_tracking.queue.connection', 'cfg-conn');

    queueOptionsGenerator()->runQueued();

    [$batch, $jobs] = queueOptionsBatch();

    expect($batch->queue())->toBe('cfg-queue')
        ->and($batch->connection())->toBe('cfg-conn')
        ->and($jobs[0]->queue)->toBe('cfg-queue')
        ->and($jobs[0]->connection)->toBe('cfg-conn');
});

it('prefers Queued over config', function () {
    Bus::fake();
    config()->set('filament-solaris.batch_tracking.queue.name', 'cfg-queue');

    queueOptionsGenerator()->runQueued(Queued::on('mine'));

    [$batch] = queueOptionsBatch();

    expect($batch->queue())->toBe('mine');
});

it('uses the app default when nothing is set', function () {
    Bus::fake();

    queueOptionsGenerator()->runQueued();

    [$batch, $jobs] = queueOptionsBatch();

    expect($batch->queue())->toBeNull()
        ->and($batch->connection())->toBeNull()
        ->and($jobs[0]->queue)->toBeNull()
        ->and($jobs[0]->connection)->toBeNull()
        ->and($jobs[0]->config->queue)->toBeNull();
});

it('rejects throttle below 1', function () {
    Queued::make()->throttle(0);
})->throws(InvalidArgumentException::class, 'AiGenerator: Queued::throttle() needs at least 1 job per minute.');

it('exposes the throttle with its default key', function () {
    expect(Queued::make()->getThrottle())->toBeNull()
        ->and(Queued::make()->throttle(30)->getThrottle())->toBe(['perMinute' => 30, 'key' => 'solaris'])
        ->and(Queued::make()->throttle(5, 'openai')->getThrottle())->toBe(['perMinute' => 5, 'key' => 'openai']);
});

it('carries the throttle into the run config', function () {
    Bus::fake();

    queueOptionsGenerator()->runQueued(Queued::make()->throttle(20, 'openai'));

    [, $jobs] = queueOptionsBatch();

    expect($jobs[0]->config->throttlePerMinute)->toBe(20)
        ->and($jobs[0]->config->throttleKey)->toBe('openai');
});

it('defaults the throttle in the run config to none', function () {
    Bus::fake();

    queueOptionsGenerator()->runQueued();

    [, $jobs] = queueOptionsBatch();

    expect($jobs[0]->config->throttlePerMinute)->toBeNull()
        ->and($jobs[0]->config->throttleKey)->toBe('solaris');
});

it('reads the throttle window from config', function () {
    expect(FilamentSolaris::config()->getThrottleWindowMinutes())->toBe(1440);

    config()->set('filament-solaris.batch_tracking.queue.throttle_window', 60);

    expect(FilamentSolaris::config()->getThrottleWindowMinutes())->toBe(60);
});

it('starts a fresh Queued from the static on()', function () {
    expect(Queued::on('ai')->getQueue())->toBe('ai')
        ->and(Queued::make()->queue('ai')->getQueue())->toBe('ai');
});

function throttledRowsGenerator(int $rows): AiGenerator
{
    return AiGenerator::make()
        ->eventSource('q-window')
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(array_map(fn (int $i) => ['name' => 'r'.$i], range(1, $rows)))->perCall(1))
        ->resultsTo(Create::records());
}

it('stretches the throttle window to cover the run', function () {
    Bus::fake();
    config()->set('filament-solaris.batch_tracking.queue.throttle_window', 10);

    throttledRowsGenerator(5)->runQueued(Queued::make()->throttle(2));

    [, $jobs] = queueOptionsBatch();

    // ceil(5 jobs / 2 per minute) + 60 = 63 > 10
    expect($jobs)->toHaveCount(5)
        ->and($jobs[0]->config->throttleWindowMinutes)->toBe(63);
});

it('keeps the config throttle window when it already covers the run', function () {
    Bus::fake();

    throttledRowsGenerator(5)->runQueued(Queued::make()->throttle(2));

    [, $jobs] = queueOptionsBatch();

    expect($jobs[0]->config->throttleWindowMinutes)->toBe(1440);
});

it('carries no throttle window for an unthrottled run', function () {
    Bus::fake();

    throttledRowsGenerator(2)->runQueued();

    [, $jobs] = queueOptionsBatch();

    expect($jobs[0]->config->throttleWindowMinutes)->toBeNull();
});

it('spreads the initial dispatch of a throttled run over minutes', function () {
    Bus::fake();
    $this->travelTo(now()->startOfMinute());

    throttledRowsGenerator(5)->runQueued(Queued::make()->throttle(2));

    [, $jobs] = queueOptionsBatch();

    $minutes = array_map(
        fn (ProcessChunkJob $job): int => $job->delay === null ? 0 : (int) now()->diffInMinutes($job->delay),
        $jobs,
    );

    expect($minutes)->toBe([0, 0, 1, 1, 2]);
});

it('caps the initial spread at 15 minutes (SQS rejects longer delays)', function () {
    Bus::fake();
    $this->travelTo(now()->startOfMinute());

    throttledRowsGenerator(20)->runQueued(Queued::make()->throttle(1));

    [, $jobs] = queueOptionsBatch();

    $minutes = array_map(
        fn (ProcessChunkJob $job): int => $job->delay === null ? 0 : (int) now()->diffInMinutes($job->delay),
        $jobs,
    );

    expect(max($minutes))->toBe(15)
        ->and(array_slice($minutes, 0, 16))->toBe(range(0, 15))
        ->and(array_slice($minutes, 16))->toBe([15, 15, 15, 15]);
});

it('does not delay the jobs of an unthrottled run', function () {
    Bus::fake();

    throttledRowsGenerator(3)->runQueued();

    [, $jobs] = queueOptionsBatch();

    expect(array_map(fn (ProcessChunkJob $job) => $job->delay, $jobs))->toBe([null, null, null]);
});
