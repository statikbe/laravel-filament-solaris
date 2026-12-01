<?php

use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Bus\PendingBatch;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\RateLimitedException;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\QueueOptionsFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

class RetriesProbeAction extends AiGenerateAction
{
    public function destination(array $userInput = []): mixed
    {
        return $this->resolveBatchDestination($userInput);
    }
}

beforeEach(function () {
    Sleep::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    AiGenerateActionFake::reset();
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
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
        foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGenerateActionFake::reset();
    QueueOptionsFormComponent::$configure = null;
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function retriesRateLimited(): RateLimitedException
{
    return RateLimitedException::forProvider('openai', 429, new RequestException(new Response(new PsrResponse(429))));
}

function runRetriesQueued(Closure $configure, array $arguments = []): PendingBatch
{
    QueueOptionsFormComponent::$configure = $configure;
    Livewire::test(QueueOptionsFormComponent::class)->callAction('queueOptions', data: $arguments);

    $found = null;
    Bus::assertBatched(function ($batch) use (&$found): bool {
        $found = $batch;

        return true;
    });

    return $found;
}

it('retries a rate-limited AI call on an inline run', function () {
    AiGenerateAction::fakeEach([
        retriesRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);
    QueueOptionsFormComponent::$configure = fn (AiGenerateAction $a) => $a->retries(1);

    Livewire::test(QueueOptionsFormComponent::class)->callAction('queueOptions');

    AiGenerateAction::assertCalledTimes(2);
    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B']);
});

it('does not retry without ->retries()', function () {
    AiGenerateAction::fakeEach([
        retriesRateLimited(),
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);
    QueueOptionsFormComponent::$configure = fn (AiGenerateAction $a) => $a;

    Livewire::test(QueueOptionsFormComponent::class)->callAction('queueOptions');

    AiGenerateAction::assertCalledTimes(1);
    expect(SeedCategory::query()->count())->toBe(0);
});

it('carries retries on a queued run', function () {
    Bus::fake();

    $batch = runRetriesQueued(fn (AiGenerateAction $a) => $a->queued()->retries(2, [1, 2]));
    $config = $batch->jobs->first()->config;

    expect($config->aiRetries)->toBe(2)
        ->and($config->aiBackoff)->toBe([1, 2]);
});

it('leaves a queued run at no retries by default', function () {
    Bus::fake();

    $config = runRetriesQueued(fn (AiGenerateAction $a) => $a->queued())->jobs->first()->config;

    expect($config->aiRetries)->toBe(0);
});

it('evaluates a retries closure with userInput', function () {
    Bus::fake();

    $config = runRetriesQueued(
        fn (AiGenerateAction $a) => $a->queued()->retries(fn (array $userInput) => (int) $userInput['lane']),
        ['lane' => '3'],
    )->jobs->first()->config;

    expect($config->aiRetries)->toBe(3);
});

it('forwards handlerTries and handlerBackoff to the row Handle', function () {
    $handle = RetriesProbeAction::make('probe')
        ->handleUsing(fn () => null)
        ->handlerTries(3)
        ->handlerBackoff([1, 2])
        ->destination();

    expect($handle)->toBeInstanceOf(Handle::class)
        ->and($handle->getTries())->toBe(3)
        ->and($handle->getBackoff())->toBe([1, 2]);
});

it('forwards handlerTries to the chunk Handle', function () {
    $handle = RetriesProbeAction::make('probe')
        ->handleChunkUsing(fn () => null)
        ->handlerTries(2)
        ->destination();

    expect($handle->getTries())->toBe(2);
});

it('ignores handlerTries without a handler', function () {
    $destination = RetriesProbeAction::make('probe')
        ->forModel(SeedCategory::class)
        ->createRecords()
        ->handlerTries(3)
        ->handlerBackoff(5)
        ->destination();

    expect($destination)->not->toBeInstanceOf(Handle::class);
});

it('validates the retry setters early', function () {
    expect(fn () => AiGenerateAction::make('a')->retries(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AiGenerateAction::make('a')->retries(1, [5, -1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AiGenerateAction::make('a')->retries(1, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AiGenerateAction::make('a')->handlerTries(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AiGenerateAction::make('a')->handlerBackoff(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AiGenerateAction::make('a')->handlerBackoff([]))->toThrow(InvalidArgumentException::class);
});

it('leaves a retries closure to be validated at execution', function () {
    expect(AiGenerateAction::make('a')->retries(fn () => -1))->toBeInstanceOf(AiGenerateAction::class);
});
