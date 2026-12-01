<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AgainRetryDecider;
use Statikbe\FilamentSolaris\Tests\Fixtures\FlakyRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\HandlerNotRetryableException;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;

beforeEach(function () {
    Sleep::fake();
    AiGenerateActionFake::reset();
    FlakyRowHandler::reset();

    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGenerateActionFake::reset();
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function retryVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => [
        'verdict' => $s->string()->required(),
    ];
}

/** Echo every batch row back as a verdict of its name. */
function retryVerdictEcho(): Closure
{
    return fn (array $batch): BatchResponse => BatchResponse::fromArray([
        'records' => array_map(
            fn (int $i): array => ['_index' => $i, 'verdict' => 'ok-'.$batch[$i]['name']],
            array_keys($batch),
        ),
        'failed' => [],
    ]);
}

function handlerRetryGenerator(Handle $handle, int $rows = 1, int $perCall = 10): AiGenerator
{
    return AiGenerator::make()
        ->schema(retryVerdictSchema())
        ->inputRows(Rows::from(array_map(fn (int $i): array => ['name' => 'r'.$i], range(0, $rows - 1)))->perCall($perCall))
        ->resultsTo($handle)
        ->responseGenerator(retryVerdictEcho());
}

// ── Inline ───────────────────────────────────────────────────────

it('retries a per-row handler with the same RowResult and counts the row as succeeded', function () {
    $received = [];

    $summary = handlerRetryGenerator(Handle::using(function (RowResult $row) use (&$received): void {
        $received[] = $row;

        if (count($received) === 1) {
            throw new RuntimeException('flaky');
        }
    })->tries(2))->runInline();

    expect($received)->toHaveCount(2)
        ->and($received[1])->toBe($received[0])
        ->and($received[1]->key)->toBe($received[0]->key)
        ->and($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(0);
    Sleep::assertSequence([Sleep::for(5)->seconds()]);
});

it('retries a bulk handler as a whole chunk', function () {
    $chunks = [];

    $summary = handlerRetryGenerator(Handle::bulk(function (array $rows) use (&$chunks): void {
        $chunks[] = $rows;

        if (count($chunks) === 1) {
            throw new RuntimeException('flaky');
        }
    })->tries(2)->backoff(7), rows: 2)->runInline();

    expect($chunks)->toHaveCount(2)
        ->and($chunks[1])->toBe($chunks[0])
        ->and($chunks[0])->toHaveCount(2)
        ->and($summary->succeeded)->toBe(2);
    Sleep::assertSequence([Sleep::for(7)->seconds()]);
});

it('fails a NotRetryable handler error at once with the handler error prefix', function () {
    $calls = 0;

    $summary = handlerRetryGenerator(Handle::using(function () use (&$calls): void {
        $calls++;

        throw new HandlerNotRetryableException('invalid row');
    })->tries(3))->runInline(Inline::make()->track());

    expect($calls)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and(SolarisBatchProblem::query()->where('type', 'failure')->sole()->reason)->toBe('handler error: invalid row');
    Sleep::assertNeverSlept();
});

it('fails the row with the last handler error once the tries are used up', function () {
    $calls = 0;

    $summary = handlerRetryGenerator(Handle::using(function () use (&$calls): void {
        $calls++;

        throw new RuntimeException('down '.$calls);
    })->tries(3)->backoff([1, 2]))->runInline(Inline::make()->track());

    expect($calls)->toBe(3)
        ->and($summary->failed)->toBe(1)
        ->and($summary->succeeded)->toBe(0)
        ->and(SolarisBatchProblem::query()->where('type', 'failure')->sole()->reason)->toBe('handler error: down 3');
    Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds()]);
});

it('lets a retryWhen closure stop the retries', function () {
    $calls = 0;

    $summary = handlerRetryGenerator(Handle::using(function () use (&$calls): void {
        $calls++;

        throw new RuntimeException('validation');
    })->tries(3)->retryWhen(fn (Throwable $e): bool => $e->getMessage() !== 'validation'))->runInline();

    expect($calls)->toBe(1)
        ->and($summary->failed)->toBe(1);
});

it('lets a RetryDecider class allow the retry', function () {
    FlakyRowHandler::reset(failures: 1);

    $summary = handlerRetryGenerator(Handle::using(FlakyRowHandler::class)->tries(2)->retryWhen(AgainRetryDecider::class))->runInline();

    expect(FlakyRowHandler::$received)->toHaveCount(2)
        ->and($summary->succeeded)->toBe(1);
});

it('keeps one attempt by default', function () {
    FlakyRowHandler::reset(failures: 1);

    $summary = handlerRetryGenerator(Handle::using(FlakyRowHandler::class))->runInline();

    expect(FlakyRowHandler::$received)->toHaveCount(1)
        ->and($summary->failed)->toBe(1);
    Sleep::assertNeverSlept();
});

// ── Queued ───────────────────────────────────────────────────────

it('retries a class row handler on the worker', function () {
    config()->set('queue.default', 'sync');
    FlakyRowHandler::reset(failures: 1);

    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'fine']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-handler-retry')
        ->schema(retryVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(FlakyRowHandler::class)->tries(2)->backoff(3)->retryWhen(AgainRetryDecider::class))
        ->runQueued();

    expect(FlakyRowHandler::$received)->toHaveCount(2)
        ->and(FlakyRowHandler::$received[1])->toBe(FlakyRowHandler::$received[0])
        ->and(FlakyRowHandler::$received[0]->key)->toBe($run->id.':0')
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(1)
        ->and($run->failed)->toBe(0);
    Sleep::assertSequence([Sleep::for(3)->seconds()]);
});

it('carries the handler retry settings in the queued run config', function () {
    Bus::fake();

    AiGenerator::make()
        ->eventSource('q-handler-retry-config')
        ->schema(retryVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class)->tries(4)->backoff([2, 9])->retryWhen(AgainRetryDecider::class))
        ->runQueued();

    $config = null;
    Bus::assertBatched(function ($batch) use (&$config): bool {
        $job = $batch->jobs->first();
        $config = $job->config;

        return $job instanceof ProcessChunkJob;
    });

    expect($config->handlerTries)->toBe(4)
        ->and($config->handlerBackoff)->toBe([2, 9])
        ->and($config->handlerRetryWhen)->toBe(AgainRetryDecider::class);
});

it('restores handler retries off from an older payload', function () {
    $config = new BatchRunConfig(
        actionName: 'a', modelClass: null, onlyColumns: [], exceptColumns: [], columnHints: [], columnEnums: [],
        identifierKey: '_index', writeTerminal: null, provider: null, model: null, timeout: null, runId: 'r',
        temperature: null, maxTokens: null, maxSteps: null, topP: null,
    );
    $data = (array) $config;
    unset($data['handlerTries'], $data['handlerBackoff'], $data['handlerRetryWhen']);

    $restored = (new ReflectionClass(BatchRunConfig::class))->newInstanceWithoutConstructor();
    $restored->__unserialize($data);

    expect($restored->handlerTries)->toBe(1)
        ->and($restored->handlerBackoff)->toBe([5, 30, 120])
        ->and($restored->handlerRetryWhen)->toBeNull();
});

it('rejects a closure retryWhen on runQueued()', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-closure-retry-when')
        ->schema(retryVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class)->tries(2)->retryWhen(fn (Throwable $e): bool => true))
        ->runQueued())
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure retryWhen to the worker — use a class implementing RetryDecider, or run inline.');

    Bus::assertNothingBatched();
    expect(SolarisBatchRun::count())->toBe(0);
});

it('reports a closure handler before a closure retryWhen', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->schema(retryVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn (RowResult $r) => null)->retryWhen(fn (Throwable $e): bool => true))
        ->runQueued())
        ->toThrow(RuntimeException::class, 'cannot serialise a closure handler');
});

// ── Validation ───────────────────────────────────────────────────

it('rejects tries below one', function () {
    Handle::using(RecordingRowHandler::class)->tries(0);
})->throws(InvalidArgumentException::class);

it('rejects a negative backoff', function () {
    Handle::using(RecordingRowHandler::class)->backoff([5, -1]);
})->throws(InvalidArgumentException::class);

it('rejects an empty backoff list', function () {
    Handle::using(RecordingRowHandler::class)->backoff([]);
})->throws(InvalidArgumentException::class);

it('rejects a retryWhen class that does not implement RetryDecider', function () {
    Handle::using(RecordingRowHandler::class)->retryWhen(RecordingRowHandler::class);
})->throws(InvalidArgumentException::class, 'RetryDecider');

it('exposes the retry settings with defaults', function () {
    $handle = Handle::using(RecordingRowHandler::class);

    expect($handle->getTries())->toBe(1)
        ->and($handle->getBackoff())->toBe([5, 30, 120])
        ->and($handle->getRetryWhen())->toBeNull();
});
