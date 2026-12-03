<?php

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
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

    config()->set('queue.connections.redis-ai', ['driver' => 'redis']);
});

afterEach(function () {
    AiGeneratorFake::reset();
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

it('skips the throttle when the job runs as a SyncJob, whatever the driver', function (string $connection) {
    $job = throttleJob(throttledConfig('run-1'), $connection);
    $job->setJob(new SyncJob(app(), '{}', $connection, 'default'));

    expect($job->middleware())->toBe([]);
})->with(['sync', 'deferred', 'background', 'failover']);

it('runs a throttled job on the sync connection even when the limit is used up', function () {
    config()->set('queue.default', 'sync');
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    RateLimiter::hit('openai');

    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    dispatch(throttleJob(throttledConfig($run->id, 1, 'openai'), 'sync'));

    expect(SeedCategory::where('name', 'A')->count())->toBe(1);
});

it('runs a throttled job on the deferred connection even when the limit is used up', function () {
    config()->set('queue.connections.deferred', ['driver' => 'deferred']);
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    RateLimiter::hit('openai');

    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    dispatch(throttleJob(throttledConfig($run->id, 1, 'openai'), 'deferred'));
    app(DeferredCallbackCollection::class)->invoke();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1);
});

it('uses the run config throttle window for retryUntil, falling back to config', function () {
    $this->travelTo(now()->startOfMinute());
    config()->set('filament-solaris.batch_tracking.queue.throttle_window', 60);

    $stretched = throttleJob(new BatchRunConfig(...[...get_object_vars(throttledConfig('run-1')), 'throttleWindowMinutes' => 500]));
    $fallback = throttleJob(throttledConfig('run-1'));

    expect($stretched->retryUntil()?->getTimestamp())->toBe(now()->addMinutes(500)->getTimestamp())
        ->and($fallback->retryUntil()?->getTimestamp())->toBe(now()->addMinutes(60)->getTimestamp());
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

    // Attempt 1 dies before the marker: its cache store is unreachable.
    $store = config('cache.default');
    config()->set('cache.default', 'unreachable');
    expect(fn () => $job->handle())->toThrow(InvalidArgumentException::class, 'Cache store [unreachable] is not defined.');
    config()->set('cache.default', $store);
    expect(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeFalse();

    // A hard crash (OOM / SIGKILL) records nothing; undo what the caught throw recorded.
    Cache::forget('solaris:job:'.$job->markerId().':recorded');
    SolarisBatchProblem::query()->delete();
    $run->refresh()->update(['failed' => 0]);

    // Attempt 2 (same job, same marker id) runs normally.
    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $job->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1)
        ->and($run->refresh()->succeeded)->toBe(1)
        ->and($run->failed)->toBe(0)
        ->and(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeTrue();
});

it('refuses to re-run a throttled job after writing started', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = throttleJob(throttledConfig($run->id));
    Cache::put('solaris:job:'.$job->markerId().':writing', true, 60);

    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'Solaris job interrupted after writing started; not re-run to avoid duplicate writes.');
    expect(SeedCategory::count())->toBe(0);
    AiGeneratorFake::getInstance()->assertNotCalled();
});

it('sets no marker and no guard for unthrottled jobs', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = throttleJob(throttledConfig($run->id, null));
    Cache::put('solaris:job:'.$job->markerId().':writing', true, 60);

    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $job->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1);
});

it('sets the marker after the AI call on a one-call-per-row job', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $config = new BatchRunConfig(...[...get_object_vars(throttledConfig($run->id)), 'onePerCall' => true]);
    $job = throttleJob($config);

    AiGenerator::fakeEach([['name' => 'A', 'slug' => 'a']]);
    $job->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1)
        ->and(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeTrue();
});

it('keeps the marker id and retry window across a serialize round trip', function () {
    $job = new ProcessChunkJob(throttledConfig('run-1'), 'Prompt', [['_index' => 0, 'name' => 'A']], chunkOffset: 3);

    $this->travel(5)->minutes();

    /** @var ProcessChunkJob $restored */
    $restored = unserialize(serialize($job));

    expect($restored->markerId())->toBe($job->markerId())
        ->and($restored->retryUntil()?->getTimestamp())->toBe($job->retryUntil()?->getTimestamp())
        ->and($restored->chunkOffset)->toBe(3)
        ->and($restored->maxExceptions)->toBe(1);
});

it('runs a job restored from a serialize round trip', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = new ProcessChunkJob(makeRunConfig($run->id), 'Create the records below.', [['_index' => 0, 'name' => 'A']]);

    /** @var ProcessChunkJob $restored */
    $restored = unserialize(serialize($job));

    expect($restored->markerId())->toBe($job->markerId())
        ->and($restored->retryUntil())->toBeNull()
        ->and($restored->maxExceptions)->toBeNull();

    AiGenerator::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $restored->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1)
        ->and($run->refresh()->succeeded)->toBe(1);
});
