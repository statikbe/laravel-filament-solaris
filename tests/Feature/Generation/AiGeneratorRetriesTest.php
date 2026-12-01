<?php

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\JobInterruptedException;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
    Sleep::fake();
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_users_table.php') as $file) {
        if (! Schema::hasTable('users')) {
            (include $file)->up();
        }
    }
    config()->set('auth.providers.users.model', NotifiableUser::class);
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
    AiGenerateActionFake::reset();
    Schema::dropIfExists('seed_categories');
    Schema::dropIfExists('users');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function retryRateLimited(?string $retryAfter = null): RateLimitedException
{
    $previous = $retryAfter === null
        ? null
        : new RequestException(new Response(new PsrResponse(429, ['Retry-After' => $retryAfter])));

    return RateLimitedException::forProvider('openai', 429, $previous);
}

function agentSequence(array $steps): void
{
    // laravel/ai's fake does not advance past an entry that throws, so walk the steps in one closure.
    $call = 0;

    SolarisAgent::fake(function () use ($steps, &$call): array {
        $step = $steps[$call++] ?? throw new RuntimeException('agentSequence exhausted');

        return $step instanceof Throwable ? throw $step : $step;
    });
}

function retryGenerator(array $rows = [['name' => 'a']]): AiGenerator
{
    return AiGenerator::make()
        ->eventSource('retrying')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from($rows))
        ->resultsTo(Create::records());
}

function retryProblems(): array
{
    return SolarisBatchProblem::query()->pluck('reason')->all();
}

// ── Inline, real agent path ─────────────────────────────────────

it('retries a rate-limited batched call inline and succeeds', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    agentSequence([
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []],
    ]);

    $summary = retryGenerator()->runInline(Inline::make()->retries(2));

    expect($summary->succeeded)->toBe(1)->and($summary->failed)->toBe(0)
        ->and(SeedCategory::count())->toBe(1);
    Sleep::assertSequence([Sleep::for(5)->seconds()]);
    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
});

it('fails the chunk with the last error once inline retries are exhausted', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    agentSequence([retryRateLimited(), retryRateLimited()]);

    $summary = retryGenerator()->runInline(Inline::make()->track()->retries(1, backoff: 7));

    expect($summary->succeeded)->toBe(0)->and($summary->failed)->toBe(1)
        ->and(retryProblems())->toBe(['Application rate limited by AI provider [openai].']);
    Sleep::assertSequence([Sleep::for(7)->seconds()]);
    Event::assertDispatchedTimes(SolarisResponseFailed::class, 2);
    Event::assertNotDispatched(SolarisResponseReceived::class);
});

it('does not retry by default', function () {
    agentSequence([retryRateLimited(), ['records' => [], 'failed' => []]]);

    $summary = retryGenerator()->runInline();

    expect($summary->failed)->toBe(1);
    Sleep::assertNeverSlept();
});

it('does not retry an InsufficientCreditsException', function () {
    Event::fake([SolarisResponseFailed::class]);
    agentSequence([
        InsufficientCreditsException::forProvider('openai'),
        ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []],
    ]);

    $summary = retryGenerator()->runInline(Inline::make()->retries(3));

    expect($summary->failed)->toBe(1)->and(SeedCategory::count())->toBe(0);
    Sleep::assertNeverSlept();
    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
});

it('does not retry a non-failoverable error', function () {
    agentSequence([
        new InvalidApiKeyException('openai', new Response(new PsrResponse(401))),
        ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []],
    ]);

    $summary = retryGenerator()->runInline(Inline::make()->retries(3));

    expect($summary->failed)->toBe(1);
    Sleep::assertNeverSlept();
});

it('waits for the provider Retry-After when it is longer than the backoff', function () {
    agentSequence([
        retryRateLimited('45'),
        ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []],
    ]);

    retryGenerator()->runInline(Inline::make()->retries(1, backoff: 5));

    Sleep::assertSequence([Sleep::for(45)->seconds()]);
});

it('caps a long Retry-After at the configured max wait', function () {
    config()->set('filament-solaris.batch_tracking.retries.max_wait', 60);
    agentSequence([
        retryRateLimited('600'),
        ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []],
    ]);

    retryGenerator()->runInline(Inline::make()->retries(1, backoff: 5));

    Sleep::assertSequence([Sleep::for(60)->seconds()]);
});

it('retries a one-call-per-row call inline', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    agentSequence([retryRateLimited(), ['name' => 'A', 'slug' => 'a']]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->retries(1));

    expect($summary->succeeded)->toBe(1)->and(SeedCategory::count())->toBe(1);
    Sleep::assertSequence([Sleep::for(5)->seconds()]);
    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
});

it('fails a one-call-per-row row with today\'s reason once retries are exhausted', function () {
    agentSequence([retryRateLimited(), retryRateLimited()]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track()->retries(1));

    expect($summary->failed)->toBe(1)
        ->and(retryProblems())->toBe(['AI call error: Application rate limited by AI provider [openai].']);
});

it('retries the from-scratch call inline', function () {
    agentSequence([
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->retries(1));

    expect($summary->succeeded)->toBe(2);
    Sleep::assertSequence([Sleep::for(5)->seconds()]);
});

it('fails the from-scratch call as today once retries are exhausted', function () {
    agentSequence([retryRateLimited(), retryRateLimited()]);

    expect(fn () => AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->retries(1)))
        ->toThrow(BatchGenerationException::class, 'Application rate limited by AI provider [openai].');

    Sleep::assertSleptTimes(1);
});

// ── Inline, internal seams ──────────────────────────────────────

it('wraps the batched response seam in the retries', function () {
    $calls = 0;

    $summary = retryGenerator()
        ->responseGenerator(function (array $batch) use (&$calls): BatchResponse {
            if (++$calls === 1) {
                throw new BatchGenerationException('limited', 0, retryRateLimited());
            }

            return BatchResponse::fromArray(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
        })
        ->runInline(Inline::make()->retries(2));

    expect($calls)->toBe(2)->and($summary->succeeded)->toBe(1);
});

it('wraps the per-row response seam in the retries', function () {
    $calls = 0;

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->rowResponseGenerator(function () use (&$calls): array {
            if (++$calls === 1) {
                throw retryRateLimited();
            }

            return ['name' => 'A'];
        })
        ->runInline(Inline::make()->retries(2));

    expect($calls)->toBe(2)->and($summary->succeeded)->toBe(1);
});

// ── Queued (sync), through the fake ─────────────────────────────

it('retries a batched call on the worker through a Throwable fake entry', function () {
    config()->set('queue.default', 'sync');
    $fake = AiGenerateActionFake::fakeEach([
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []],
    ]);

    $run = retryGenerator()->runQueued(Queued::make()->retries(2));

    $fake->assertCalledTimes(2);
    expect($run->refresh()->succeeded)->toBe(1)->and($run->failed)->toBe(0)
        ->and(SeedCategory::count())->toBe(1);
    Sleep::assertSequence([Sleep::for(5)->seconds()]);
});

it('fails the batched chunk on the worker once retries are exhausted', function () {
    config()->set('queue.default', 'sync');
    AiGenerateActionFake::fakeEach([retryRateLimited(), retryRateLimited()]);

    $run = retryGenerator()->runQueued(Queued::make()->retries(1));

    expect($run->refresh()->failed)->toBe(1)
        ->and(retryProblems())->toBe(['Application rate limited by AI provider [openai].']);
});

it('retries a one-call-per-row call on the worker through a Throwable fake entry', function () {
    config()->set('queue.default', 'sync');
    $fake = AiGenerateActionFake::fakeEach([retryRateLimited(), ['name' => 'A', 'slug' => 'a']]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runQueued(Queued::make()->retries(1));

    $fake->assertCalledTimes(2);
    expect($run->refresh()->succeeded)->toBe(1);
});

it('fails a one-call-per-row row on the worker with today\'s reason once retries are exhausted', function () {
    config()->set('queue.default', 'sync');
    AiGenerateActionFake::fakeEach([retryRateLimited(), retryRateLimited()]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runQueued(Queued::make()->retries(1));

    expect($run->refresh()->failed)->toBe(1)
        ->and(retryProblems())->toBe(['AI call error: Application rate limited by AI provider [openai].']);
});

it('does not retry an InsufficientCreditsException on the worker', function () {
    config()->set('queue.default', 'sync');
    $fake = AiGenerateActionFake::fakeEach([
        InsufficientCreditsException::forProvider('openai'),
        ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []],
    ]);

    $run = retryGenerator()->runQueued(Queued::make()->retries(3));

    $fake->assertCalledTimes(1);
    expect($run->refresh()->failed)->toBe(1);
    Sleep::assertNeverSlept();
});

it('carries the AI retry settings into the run config', function () {
    Bus::fake();

    retryGenerator()->runQueued(Queued::make()->retries(2, backoff: [1, 2]));

    Bus::assertBatched(fn ($batch) => $batch->jobs->first()->config->aiRetries === 2
        && $batch->jobs->first()->config->aiBackoff === [1, 2]);
});

// ── Worker: throttle marker + usage events per attempt ──────────

function retryJob(string $runId, array $overrides = []): ProcessChunkJob
{
    $config = new BatchRunConfig(...[...get_object_vars(makeRunConfig($runId)), 'aiRetries' => 2, ...$overrides]);

    return new ProcessChunkJob($config, 'Create the records below.', [['_index' => 0, 'name' => 'A']]);
}

it('sets the writing marker once after a retried throttled job succeeds, counting its rows once', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = retryJob($run->id, ['throttlePerMinute' => 10]);
    AiGenerateActionFake::fakeEach([
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []],
    ]);

    $markerDuringFailedAttempt = null;
    Sleep::whenFakingSleep(function () use ($job, &$markerDuringFailedAttempt) {
        $markerDuringFailedAttempt = Cache::has('solaris:job:'.$job->markerId().':writing');
    });

    $job->handle();

    expect($markerDuringFailedAttempt)->toBeFalse()
        ->and(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeTrue()
        ->and($run->refresh()->succeeded)->toBe(1)
        ->and($run->failed)->toBe(0)
        ->and(SeedCategory::count())->toBe(1);
});

it('dispatches one Failed event per failed attempt and one Received on the worker', function () {
    // The worker looks the run user up only when a usage listener is registered.
    Event::listen(SolarisResponseFailed::class, fn () => null);
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    $user = NotifiableUser::create(['name' => 'A', 'email' => 'a@x.test', 'password' => 'x']);
    $run = SolarisBatchRun::create([
        'action_name' => 'importCategories', 'user_id' => (string) $user->getKey(),
        'status' => BatchRunStatus::Processing, 'total' => 1,
    ]);
    agentSequence([
        retryRateLimited(),
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []],
    ]);

    retryJob($run->id)->handle();

    Event::assertDispatchedTimes(SolarisResponseFailed::class, 2);
    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $e): bool => $e->user?->is($user) === true
        && $e->livewireComponent === null);
    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(30)->seconds()]);
    expect($run->refresh()->succeeded)->toBe(1);
});

it('retries a per-row call on the worker through the real agent', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    agentSequence([retryRateLimited(), ['name' => 'A', 'slug' => 'a']]);

    retryJob($run->id, ['onePerCall' => true])->handle();

    expect($run->refresh()->succeeded)->toBe(1);
    Sleep::assertSleptTimes(1);
});

it('retries the from-scratch call on the worker', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 0]);
    agentSequence([
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    $config = new BatchRunConfig(...[...get_object_vars(makeRunConfig($run->id)), 'aiRetries' => 1]);
    (new ProcessChunkJob($config, 'Create two records.', []))->handle();

    expect($run->refresh()->succeeded)->toBe(2)->and($run->failed)->toBe(0)
        ->and(SeedCategory::count())->toBe(2);
    Sleep::assertSleptTimes(1);
});

it('leaves no writing marker when a throttled job exhausts its AI retries', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = retryJob($run->id, ['throttlePerMinute' => 10, 'aiRetries' => 1]);
    agentSequence([retryRateLimited(), retryRateLimited()]);

    $job->handle();

    expect(Cache::has('solaris:job:'.$job->markerId().':writing'))->toBeFalse()
        ->and($run->refresh()->failed)->toBe(1)
        ->and(SeedCategory::count())->toBe(0);
});

it('stops before writing when a parallel instance started writing after the AI call', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = retryJob($run->id, ['throttlePerMinute' => 10]);
    agentSequence([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    // The start-of-handle check has passed by now: simulate the parallel instance setting the marker.
    Event::listen(SolarisResponseReceived::class, fn () => Cache::add('solaris:job:'.$job->markerId().':writing', true, 60));

    expect(fn () => $job->handle())
        ->toThrow(RuntimeException::class, 'Solaris job interrupted after writing started; not re-run to avoid duplicate writes.');
    expect(SeedCategory::count())->toBe(0)
        ->and($run->refresh()->succeeded)->toBe(0)
        ->and($run->failed)->toBe(1);
});

it('fails the job, not the row, when a parallel per-row instance started writing', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = retryJob($run->id, ['onePerCall' => true, 'throttlePerMinute' => 10]);
    agentSequence([['name' => 'A', 'slug' => 'a']]);
    Event::listen(SolarisResponseReceived::class, fn () => Cache::add('solaris:job:'.$job->markerId().':writing', true, 60));

    expect(fn () => $job->handle())
        ->toThrow(JobInterruptedException::class, 'Solaris job interrupted after writing started; not re-run to avoid duplicate writes.');
    expect(SeedCategory::count())->toBe(0)
        ->and($run->refresh()->succeeded)->toBe(0)
        ->and($run->failed)->toBe(1)
        ->and(retryProblems())->toBe(['job failed: Solaris job interrupted after writing started; not re-run to avoid duplicate writes.']);
});

it('records nothing for a per-row collision when the other instance already recorded the row', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $job = retryJob($run->id, ['onePerCall' => true, 'throttlePerMinute' => 10]);
    agentSequence([['name' => 'A', 'slug' => 'a']]);
    // The first instance finished: it wrote, counted the row and set the recorded marker.
    $run->increment('succeeded');
    Cache::put('solaris:job:'.$job->markerId().':recorded', true, 60);
    Event::listen(SolarisResponseReceived::class, fn () => Cache::add('solaris:job:'.$job->markerId().':writing', true, 60));

    expect(fn () => $job->handle())->toThrow(JobInterruptedException::class);
    expect($run->refresh()->succeeded)->toBe(1)
        ->and($run->failed)->toBe(0)
        ->and(retryProblems())->toBe([]);
});

it('fails the chunk, not the job, when run-level attachments cannot be rehydrated', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    agentSequence([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $job = new ProcessChunkJob(makeRunConfig($run->id), 'Create.', [['_index' => 0, 'name' => 'A']], [['type' => 'stored-image']]);

    $job->handle();

    expect($run->refresh()->failed)->toBe(1)
        ->and(retryProblems())->toBe(['Cannot reconstruct [stored-image] attachment because [path] is missing or invalid.']);
});

it('looks the run user up once per job, and only for usage listeners', function () {
    $user = NotifiableUser::create(['name' => 'A', 'email' => 'a@x.test', 'password' => 'x']);
    $run = SolarisBatchRun::create([
        'action_name' => 'importCategories', 'user_id' => (string) $user->getKey(),
        'status' => BatchRunStatus::Processing, 'total' => 1,
    ]);
    $userQueries = 0;
    DB::listen(function ($query) use (&$userQueries) {
        $userQueries += str_contains($query->sql, 'from "users"') ? 1 : 0;
    });
    $records = ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []];

    agentSequence([retryRateLimited(), $records]);
    retryJob($run->id)->handle();
    expect($userQueries)->toBe(0);

    $seen = [];
    Event::listen(SolarisResponseFailed::class, function (SolarisResponseFailed $e) use (&$seen) {
        $seen[] = $e->user?->getKey();
    });
    Event::listen(SolarisResponseReceived::class, function (SolarisResponseReceived $e) use (&$seen) {
        $seen[] = $e->user?->getKey();
    });
    agentSequence([retryRateLimited(), retryRateLimited(), $records]);
    retryJob($run->id)->handle();

    expect($userQueries)->toBe(1)
        ->and($seen)->toBe([$user->getKey(), $user->getKey(), $user->getKey()]);
});

// ── Usage listeners never fail a call ───────────────────────────

it('keeps a paid-for call when a Received listener throws', function () {
    Event::listen(SolarisResponseReceived::class, fn () => throw new RuntimeException('listener broke'));
    agentSequence([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);

    $summary = retryGenerator()->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(1)->and($summary->failed)->toBe(0)
        ->and(SeedCategory::count())->toBe(1)
        ->and(retryProblems())->toBe([]);
});

it('keeps a paid-for per-row call when a Received listener throws', function () {
    Event::listen(SolarisResponseReceived::class, fn () => throw new RuntimeException('listener broke'));
    agentSequence([['name' => 'A', 'slug' => 'a']]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runInline();

    expect($summary->succeeded)->toBe(1)->and(SeedCategory::count())->toBe(1);
});

it('keeps a paid-for worker call when a Received listener throws', function () {
    Event::listen(SolarisResponseReceived::class, fn () => throw new RuntimeException('listener broke'));
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    agentSequence([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);

    retryJob($run->id)->handle();

    expect($run->refresh()->succeeded)->toBe(1)->and($run->failed)->toBe(0)
        ->and(SeedCategory::count())->toBe(1);
});

it('retries the AI error, not a throwing Failed listener', function () {
    Event::listen(SolarisResponseFailed::class, fn () => throw new RuntimeException('listener broke'));
    agentSequence([
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []],
    ]);

    $summary = retryGenerator()->runInline(Inline::make()->retries(1));

    expect($summary->succeeded)->toBe(1)->and(SeedCategory::count())->toBe(1);
    Sleep::assertSleptTimes(1);
});

it('reports the AI error, not a throwing Failed listener, once retries are exhausted', function () {
    Event::listen(SolarisResponseFailed::class, fn () => throw new RuntimeException('listener broke'));
    agentSequence([retryRateLimited()]);

    $summary = retryGenerator()->runInline(Inline::make()->track());

    expect($summary->failed)->toBe(1)
        ->and(retryProblems())->toBe(['Application rate limited by AI provider [openai].']);
});

it('retries the AI error on the worker when a Failed listener throws', function () {
    Event::listen(SolarisResponseFailed::class, fn () => throw new RuntimeException('listener broke'));
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    agentSequence([
        retryRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []],
    ]);

    retryJob($run->id)->handle();

    expect($run->refresh()->succeeded)->toBe(1);
    Sleep::assertSleptTimes(1);
});
