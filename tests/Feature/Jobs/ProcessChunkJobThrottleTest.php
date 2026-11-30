<?php

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFakeException;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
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

    config()->set('queue.connections.redis-ai', ['driver' => 'redis']);
});

afterEach(function () {
    AiGenerateActionFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function throttledConfig(string $runId, ?int $perMinute = 10, string $key = 'solaris'): BatchRunConfig
{
    $base = makeRunConfig($runId);

    return new BatchRunConfig(...[...get_object_vars($base), 'throttlePerMinute' => $perMinute, 'throttleKey' => $key]);
}

function throttleJob(BatchRunConfig $config, ?string $connection = 'redis-ai'): ProcessChunkJob
{
    $job = new ProcessChunkJob(
        config: $config,
        prompt: 'Create the records below.',
        rowDescriptors: [['_index' => 0, 'name' => 'A']],
    );

    return $connection === null ? $job : $job->onConnection($connection);
}

it('adds RateLimited middleware only to throttled jobs', function () {
    $throttled = throttleJob(throttledConfig('run-1'))->middleware();
    $plain = throttleJob(throttledConfig('run-1', null))->middleware();

    expect($throttled)->toHaveCount(1)
        ->and($throttled[0])->toBeInstanceOf(RateLimited::class)
        ->and((fn () => $this->limiterName)->call($throttled[0]))->toBe('solaris')
        ->and($plain)->toBe([]);
});

it('skips the throttle on the sync connection', function () {
    config()->set('queue.default', 'sync');

    expect(throttleJob(throttledConfig('run-1'), 'sync')->middleware())->toBe([])
        ->and(throttleJob(throttledConfig('run-1'), null)->middleware())->toBe([]);
});

it('sets retryUntil and maxExceptions for throttled jobs', function () {
    $this->travelTo(now()->startOfMinute());
    config()->set('filament-solaris.batch_tracking.queue.throttle_window', 60);

    $job = throttleJob(throttledConfig('run-1'));
    $expected = now()->addMinutes(60)->getTimestamp();

    $this->travel(5)->minutes();

    expect($job->retryUntil()?->getTimestamp())->toBe($expected)
        ->and($job->maxExceptions)->toBe(1)
        ->and(unserialize(serialize($job))->retryUntil()?->getTimestamp())->toBe($expected);
});

it('keeps tries 1 and no retryUntil for unthrottled jobs', function () {
    $job = throttleJob(throttledConfig('run-1', null));

    expect($job->tries)->toBe(1)
        ->and($job->retryUntil())->toBeNull()
        ->and($job->maxExceptions)->toBeNull()
        ->and($job->middleware())->toBe([]);
});

it('registers a solaris limiter keyed by the throttle key', function () {
    $limiter = RateLimiter::limiter('solaris');

    $limit = $limiter(throttleJob(throttledConfig('run-1', 30, 'openai')));

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(30)
        ->and($limit->decaySeconds)->toBe(60)
        ->and($limit->key)->toBe('openai')
        ->and($limiter(throttleJob(throttledConfig('run-1', null))))->toEqual(Limit::none())
        ->and($limiter(new stdClass))->toEqual(Limit::none());
});

it('re-runs a throttled job that crashed before writing', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = throttleJob(throttledConfig($run->id));

    // Attempt 1 crashes inside the AI call (exhausted fake queue), before the marker.
    AiGenerateAction::fakeEach([]);
    expect(fn () => $job->handle())->toThrow(AiGenerateActionFakeException::class);
    expect(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeFalse();

    // Attempt 2 (same job, same marker id) runs normally.
    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $job->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1)
        ->and($run->refresh()->succeeded)->toBe(1)
        ->and(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeTrue();
});

it('refuses to re-run a throttled job after writing started', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = throttleJob(throttledConfig($run->id));
    Cache::put('solaris:job:'.$job->markerId().':writing', true, 60);

    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'Solaris job interrupted after writing started; not re-run to avoid duplicate writes.');
    expect(SeedCategory::count())->toBe(0);
    AiGenerateActionFake::getInstance()->assertNotCalled();
});

it('sets no marker and no guard for unthrottled jobs', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = throttleJob(throttledConfig($run->id, null));
    Cache::put('solaris:job:'.$job->markerId().':writing', true, 60);

    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $job->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1);
});

it('sets the marker after the AI call on a one-call-per-row job', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $config = new BatchRunConfig(...[...get_object_vars(throttledConfig($run->id)), 'onePerCall' => true]);
    $job = throttleJob($config);

    AiGenerateAction::fakeEach([['name' => 'A', 'slug' => 'a']]);
    $job->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1)
        ->and(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeTrue();
});
