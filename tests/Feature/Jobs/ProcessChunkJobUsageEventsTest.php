<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Exceptions\AiException;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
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
});

afterEach(function () {
    AiGenerateActionFake::reset();
    Schema::dropIfExists('seed_categories');
    Schema::dropIfExists('users');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function usageRun(?string $userId = null): SolarisBatchRun
{
    return SolarisBatchRun::create([
        'action_name' => 'importCategories', 'user_id' => $userId,
        'status' => BatchRunStatus::Processing, 'total' => 1,
    ]);
}

function usageConfig(string $runId, array $overrides = []): BatchRunConfig
{
    return new BatchRunConfig(...[...get_object_vars(makeRunConfig($runId)), 'actionClass' => 'App\\Actions\\ImportCategories', ...$overrides]);
}

it('dispatches SolarisResponseReceived from a batched worker call with config + run context', function () {
    // The worker looks the run user up only when a usage listener is registered.
    Event::listen(SolarisResponseReceived::class, fn () => null);
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    SolarisAgent::fake([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $user = NotifiableUser::create(['name' => 'A', 'email' => 'a@x.test', 'password' => 'x']);
    $run = usageRun((string) $user->getKey());

    (new ProcessChunkJob(usageConfig($run->id), 'p', [['_index' => 0, 'name' => 'a']]))->handle();

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertNotDispatched(SolarisResponseFailed::class);
    Event::assertDispatched(SolarisResponseReceived::class, fn (SolarisResponseReceived $e): bool => $e->actionName === 'importCategories'
        && $e->actionClass === 'App\\Actions\\ImportCategories'
        && $e->user?->is($user) === true
        && $e->livewireComponent === null
        && $e->durationMs >= 0);
    expect(SeedCategory::count())->toBe(1);
});

it('dispatches SolarisResponseFailed from a failed batched worker call and keeps the cause', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    SolarisAgent::fake(fn () => throw new AiException('provider down'));
    $run = usageRun();

    (new ProcessChunkJob(usageConfig($run->id), 'p', [['_index' => 0, 'name' => 'a']]))->handle();

    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertNotDispatched(SolarisResponseReceived::class);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $e): bool => $e->exception->getMessage() === 'provider down'
        && $e->actionClass === 'App\\Actions\\ImportCategories'
        && $e->user === null
        && $e->livewireComponent === null);
    expect(SolarisBatchProblem::where('batch_run_id', $run->id)->value('reason'))->toBe('provider down');
});

it('dispatches the events from a per-row worker call', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    SolarisAgent::fake([['name' => 'A', 'slug' => 'a']]);
    $run = usageRun();

    (new ProcessChunkJob(usageConfig($run->id, ['onePerCall' => true]), 'p', [['_index' => 0, 'name' => 'a']]))->handle();

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertDispatched(SolarisResponseReceived::class, fn (SolarisResponseReceived $e): bool => $e->actionName === 'importCategories' && $e->user === null);
});

it('dispatches SolarisResponseFailed from a failed per-row worker call, wrapping a non-AI error', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    SolarisAgent::fake(fn () => throw new RuntimeException('socket closed'));
    $run = usageRun();

    (new ProcessChunkJob(usageConfig($run->id, ['onePerCall' => true]), 'p', [['_index' => 0, 'name' => 'a']]))->handle();

    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $e): bool => $e->exception instanceof AiException
        && $e->exception->getPrevious() instanceof RuntimeException);
    expect(SolarisBatchProblem::where('batch_run_id', $run->id)->value('reason'))->toBe('AI call error: socket closed');
});

it('falls back to ProcessChunkJob as action class for an older payload without one', function () {
    Event::fake([SolarisResponseReceived::class]);
    SolarisAgent::fake([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $run = usageRun();

    (new ProcessChunkJob(usageConfig($run->id, ['actionClass' => null]), 'p', [['_index' => 0, 'name' => 'a']]))->handle();

    Event::assertDispatched(SolarisResponseReceived::class, fn (SolarisResponseReceived $e): bool => $e->actionClass === ProcessChunkJob::class);
});

it('defaults actionClass to null when an older payload lacks it', function () {
    $properties = get_object_vars(usageConfig('run-1'));
    unset($properties['actionClass']);
    $body = implode('', array_map(fn (string $name): string => serialize($name).serialize($properties[$name]), array_keys($properties)));
    $old = 'O:'.strlen(BatchRunConfig::class).':"'.BatchRunConfig::class.'":'.count($properties).':{'.$body.'}';

    expect(unserialize($old)->actionClass)->toBeNull();
});

it('carries the generator source class into the run config', function () {
    Bus::fake();

    AiGenerator::make()
        ->eventSource('importCategories', 'App\\Actions\\ImportCategories')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runQueued();

    Bus::assertBatched(fn ($batch) => $batch->jobs->first()->config->actionClass === 'App\\Actions\\ImportCategories');
});
