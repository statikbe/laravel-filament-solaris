<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingRowHandler;

// Spec 57 item 14: a handler that finally fails (after its retries) is
// report()ed once per failed invocation; Create / Update write failures are not.

beforeEach(function () {
    Sleep::fake();
    Exceptions::fake();
    AiGenerateActionFake::reset();
    ThrowingRowHandler::reset();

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
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function reportingVerdictGenerator(Handle $handle, int $rows = 3, int $perCall = 10): AiGenerator
{
    return AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from(array_map(fn (int $i): array => ['name' => 'r'.$i], range(0, $rows - 1)))->perCall($perCall))
        ->resultsTo($handle)
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => array_map(
                fn (int $i): array => ['_index' => $i, 'verdict' => 'ok-'.$batch[$i]['name']],
                array_keys($batch),
            ),
            'failed' => [],
        ]));
}

// ── Inline ───────────────────────────────────────────────────────

it('reports a failing per-row handler once and fails the row with the same reason', function () {
    $error = new RuntimeException('bad row');

    $summary = reportingVerdictGenerator(Handle::using(function (RowResult $row) use ($error): void {
        if ($row->index === 1) {
            throw $error;
        }
    }))->runInline(Inline::make()->track());

    expect($summary->failed)->toBe(1)
        ->and($summary->succeeded)->toBe(2)
        ->and(SolarisBatchProblem::query()->where('type', 'failure')->sole()->reason)->toBe('handler error: bad row');
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e === $error);
});

it('reports a failing bulk handler once per chunk, not per row', function () {
    $summary = reportingVerdictGenerator(Handle::bulk(function (array $rows): void {
        throw new RuntimeException('chunk down');
    }))->runInline(Inline::make()->track());

    expect($summary->failed)->toBe(3)
        ->and($summary->succeeded)->toBe(0)
        ->and(SolarisBatchProblem::query()->where('type', 'failure')->pluck('reason')->unique()->all())->toBe(['handler error: chunk down']);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'chunk down');
});

it('reports nothing when a retried handler eventually succeeds', function () {
    $calls = 0;

    $summary = reportingVerdictGenerator(Handle::using(function () use (&$calls): void {
        if (++$calls <= 2) {
            throw new RuntimeException('flaky '.$calls);
        }
    })->tries(3), rows: 1)->runInline();

    expect($calls)->toBe(3)
        ->and($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(0);
    Exceptions::assertNothingReported();
});

it('reports only the last error once when every try fails', function () {
    $calls = 0;

    $summary = reportingVerdictGenerator(Handle::using(function () use (&$calls): void {
        throw new RuntimeException('down '.++$calls);
    })->tries(3), rows: 1)->runInline();

    expect($calls)->toBe(3)
        ->and($summary->failed)->toBe(1);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'down 3');
});

// ── Queued ───────────────────────────────────────────────────────

it('reports a failing handler once on the queued worker', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'fine']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-handler-report')
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(ThrowingRowHandler::class))
        ->runQueued();

    expect(ThrowingRowHandler::$calls)->toBe(1)
        ->and($run->refresh()->failed)->toBe(1)
        ->and(SolarisBatchProblem::query()->where('type', 'failure')->sole()->reason)->toBe('handler error: handler failed');
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'handler failed');
});

// ── Write terminals stay unreported ──────────────────────────────

it('does not report a Create write failure', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->prompt('Generate categories')
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => null]],
            'failed' => [],
        ]))
        ->runInline();

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1);
    Exceptions::assertNothingReported();
});

it('does not report an Update write failure', function () {
    $one = SeedCategory::create(['name' => 'old-1']);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::query()->get()))
        ->resultsTo(Update::records())
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['id' => $one->id, 'name' => null]],
            'failed' => [],
        ]))
        ->runInline();

    expect($summary->succeeded)->toBe(0)
        ->and($summary->failed)->toBe(1)
        ->and($one->refresh()->name)->toBe('old-1');
    Exceptions::assertNothingReported();
});

// ── AiGenerateAction ─────────────────────────────────────────────

it('reports a throwing forModel single-call handler once', function () {
    SolarisAgent::fake([['records' => [
        ['_index' => 0, 'name' => 'Tech'],
        ['_index' => 1, 'name' => 'Art'],
    ], 'failed' => []]]);

    AiGenerateAction::make('seed')
        ->prompt('Generate categories.')
        ->forModel(SeedCategory::class)
        ->count(2)
        ->handleUsing(fn ($data) => throw new RuntimeException('handler boom'))
        ->execute();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'handler boom');
});

it('reports a throwing custom-schema single-call handler once', function () {
    SolarisAgent::fake([['summary' => 'All good']]);

    AiGenerateAction::make('summarise')
        ->prompt('Summarise this.')
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])
        ->handleUsing(fn (array $data) => throw new RuntimeException('handler boom'))
        ->execute();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'handler boom');
});
