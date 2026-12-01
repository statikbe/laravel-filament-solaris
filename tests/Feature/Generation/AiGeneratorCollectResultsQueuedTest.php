<?php

use Illuminate\Database\QueryException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\ListChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ValueRowHandler;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingHandler::$received = [];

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

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingHandler::$received = [];
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function queuedCollectSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

/** @return array<int, array{name: string}> */
function queuedCollectRows(int $count): array
{
    return array_map(fn (int $i): array => ['name' => 'r'.$i], range(0, $count - 1));
}

/** Two batched chunks (2 + 1 rows) creating A, B, C. */
function fakeThreeCreatedRows(): void
{
    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);
}

/** The summary the queued run's FinalizeRun handed to its completion handler. */
function queuedSummary(): BatchSummary
{
    expect(RecordingHandler::$received)->toHaveCount(1);

    return RecordingHandler::$received[0];
}

/** @return array<int, SolarisBatchResult> */
function queuedStoredResults(): array
{
    return SolarisBatchResult::query()->orderBy('index')->get()->all();
}

// ── Collecting on the worker ─────────────────────────────────────

it('stores the created models on a batched queued run, keyed on the run id with run-wide indexes', function () {
    fakeThreeCreatedRows();

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    $results = queuedStoredResults();

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(3)
        ->and(array_map(fn (SolarisBatchResult $r) => $r->index, $results))->toBe([0, 1, 2])
        ->and(array_map(fn (SolarisBatchResult $r) => $r->key, $results))->toBe([$run->id.':0', $run->id.':1', $run->id.':2'])
        ->and(array_map(fn (SolarisBatchResult $r) => $r->subject->name, $results))->toBe(['A', 'B', 'C'])
        ->and(array_map(fn (SolarisBatchResult $r) => $r->batch_run_id, $results))->each->toBe($run->id);
});

it('stores the updated models on a queued run', function () {
    $one = SeedCategory::create(['name' => 'old-1']);
    $two = SeedCategory::create(['name' => 'old-2']);

    AiGenerateActionFake::fakeEach([
        ['records' => [['id' => $two->id, 'name' => 'new-2'], ['id' => $one->id, 'name' => 'new-1']], 'failed' => []],
    ]);

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')->get()))
        ->resultsTo(Update::records()->collectResults())
        ->runQueued();

    $results = queuedStoredResults();

    expect(array_map(fn (SolarisBatchResult $r) => $r->subject_id, $results))->toBe([(string) $one->id, (string) $two->id])
        ->and($results[1]->subject->name)->toBe('new-2');
});

it('collects one result per row on a queued one-call-per-row run', function () {
    AiGenerateActionFake::fakeEach([['name' => 'A'], ['name' => 'B']]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(2))->onePerCall())
        ->resultsTo(Create::records()->collectResults())
        ->runQueued();

    $results = queuedStoredResults();

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->key, $r->subject->name], $results))
        ->toBe([[0, $run->id.':0', 'A'], [1, $run->id.':1', 'B']]);
});

it('stores a class row handler return as the value on the worker', function () {
    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'x'], ['_index' => 1, 'verdict' => 'y']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'z']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->schema(queuedCollectSchema())
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Handle::using(ValueRowHandler::class)->collectResults())
        ->runQueued();

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->key, $r->value], queuedStoredResults()))->toBe([
        [0, $run->id.':0', ['index' => 0, 'output' => ['verdict' => 'x']]],
        [1, $run->id.':1', ['index' => 1, 'output' => ['verdict' => 'y']]],
        [2, $run->id.':2', ['index' => 2, 'output' => ['verdict' => 'z']]],
    ]);
});

it('stores a per-row handler return on a queued one-call-per-row run', function () {
    AiGenerateActionFake::fakeEach([['verdict' => 'x'], ['verdict' => 'y']]);

    AiGenerator::make()
        ->schema(queuedCollectSchema())
        ->inputRows(Rows::from(queuedCollectRows(2))->onePerCall())
        ->resultsTo(Handle::using(ValueRowHandler::class)->collectResults())
        ->runQueued();

    expect(array_map(fn (SolarisBatchResult $r) => $r->value, queuedStoredResults()))->toBe([
        ['index' => 0, 'output' => ['verdict' => 'x']],
        ['index' => 1, 'output' => ['verdict' => 'y']],
    ]);
});

it('spreads a class chunk handler list over its rows on the worker', function () {
    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'x'], ['_index' => 1, 'verdict' => 'y']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'z']], 'failed' => []],
    ]);

    AiGenerator::make()
        ->schema(queuedCollectSchema())
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Handle::bulk(ListChunkHandler::class)->collectResults())
        ->runQueued();

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], queuedStoredResults()))
        ->toBe([[0, 'row-0'], [1, 'row-1'], [2, 'row-2']]);
});

it('records collect_results in the run meta at dispatch', function () {
    fakeThreeCreatedRows();

    $on = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->runQueued();

    fakeThreeCreatedRows();

    $off = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records())
        ->runQueued();

    expect($on->refresh()->meta['collect_results'])->toBeTrue()
        ->and($off->refresh()->meta)->not->toHaveKey('collect_results');
});

// ── The summary ──────────────────────────────────────────────────

it('fills the queued summary with the results ordered by index, subject eager-loaded', function () {
    fakeThreeCreatedRows();

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    $summary = queuedSummary();

    expect($summary->results)->toHaveCount(3)
        ->and($summary->results)->each->toBeInstanceOf(SolarisBatchResult::class)
        ->and(array_map(fn (SolarisBatchResult $r) => $r->index, $summary->results))->toBe([0, 1, 2])
        ->and(array_map(fn (SolarisBatchResult $r) => $r->relationLoaded('subject'), $summary->results))->toBe([true, true, true])
        ->and($summary->results[2]->subject->name)->toBe('C')
        ->and($summary->resultsTruncated)->toBeFalse();
});

it('orders FinalizeRun summary results by index whatever the insert order', function () {
    $run = SolarisBatchRun::start('act', null, null, 3, [], [RecordingHandler::class], true, collectResults: true);
    $models = [SeedCategory::create(['name' => 'a']), SeedCategory::create(['name' => 'b']), SeedCategory::create(['name' => 'c'])];

    foreach ([2, 0, 1] as $index) {
        SolarisBatchResult::create([
            'batch_run_id' => $run->id,
            'index' => $index,
            'key' => $run->id.':'.$index,
            'subject_type' => $models[$index]->getMorphClass(),
            'subject_id' => (string) $models[$index]->getKey(),
        ]);
    }

    (new FinalizeRun($run->id, 'act'))->handle();

    $summary = queuedSummary();

    expect(array_map(fn (SolarisBatchResult $r) => $r->index, $summary->results))->toBe([0, 1, 2])
        ->and(array_map(fn (SolarisBatchResult $r) => $r->subject->name, $summary->results))->toBe(['a', 'b', 'c']);
});

it('caps the queued summary at summary_limit and flags it truncated', function () {
    config()->set('filament-solaris.batch_tracking.results.summary_limit', 2);
    fakeThreeCreatedRows();

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    $summary = queuedSummary();

    expect(array_map(fn (SolarisBatchResult $r) => $r->index, $summary->results))->toBe([0, 1])
        ->and($summary->resultsTruncated)->toBeTrue()
        ->and(SolarisBatchResult::count())->toBe(3);
});

it('does not flag the summary truncated when the results exactly fill summary_limit', function () {
    config()->set('filament-solaris.batch_tracking.results.summary_limit', 3);
    fakeThreeCreatedRows();

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    expect(queuedSummary()->results)->toHaveCount(3)
        ->and(queuedSummary()->resultsTruncated)->toBeFalse();
});

it('fills a tracked inline summary from the table, capped and ordered, subject eager-loaded', function () {
    config()->set('filament-solaris.batch_tracking.results.summary_limit', 2);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => array_map(fn (int $i): array => ['_index' => $i, 'name' => strtoupper($batch[$i]['name'])], array_keys($batch)),
            'failed' => [],
        ]))
        ->runInline(Inline::make()->track());

    expect($summary->results)->toHaveCount(2)
        ->and($summary->results)->each->toBeInstanceOf(SolarisBatchResult::class)
        ->and(array_map(fn (SolarisBatchResult $r) => $r->index, $summary->results))->toBe([0, 1])
        ->and($summary->results[0]->relationLoaded('subject'))->toBeTrue()
        ->and($summary->results[1]->subject->name)->toBe('R1')
        ->and($summary->resultsTruncated)->toBeTrue();
});

it('returns CollectedResults on an untracked inline summary, ordered by index and capped', function () {
    config()->set('filament-solaris.batch_tracking.results.summary_limit', 2);

    $one = SeedCategory::create(['name' => 'old-1']);
    $two = SeedCategory::create(['name' => 'old-2']);
    $three = SeedCategory::create(['name' => 'old-3']);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')->get()))
        ->resultsTo(Update::records()->collectResults())
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [
                ['id' => $three->id, 'name' => 'new-3'],
                ['id' => $two->id, 'name' => 'new-2'],
                ['id' => $one->id, 'name' => 'new-1'],
            ],
            'failed' => [],
        ]))
        ->runInline();

    expect($summary->runId)->toBeNull()
        ->and($summary->results)->toHaveCount(2)
        ->and($summary->results)->each->toBeInstanceOf(CollectedResult::class)
        ->and(array_map(fn (CollectedResult $r) => $r->index, $summary->results))->toBe([0, 1])
        ->and(array_map(fn (CollectedResult $r) => $r->subject?->name, $summary->results))->toBe(['new-1', 'new-2'])
        ->and($summary->resultsTruncated)->toBeTrue()
        ->and(SolarisBatchResult::count())->toBe(0);
});

it('leaves the summary results empty when collection is off', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(2)))
        ->resultsTo(Create::records())
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => array_map(fn (int $i): array => ['_index' => $i, 'name' => 'X'], array_keys($batch)),
            'failed' => [],
        ]))
        ->runInline();

    expect($summary->results)->toBe([])
        ->and($summary->resultsTruncated)->toBeFalse();
});

// ── Robustness: collection off never touches the results table ──

it('completes a queued run without the results table when collection is off, and never queries it', function () {
    Schema::drop('solaris_batch_results');
    DB::enableQueryLog();
    fakeThreeCreatedRows();

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records())
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    $touched = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'solaris_batch_results'));

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(3)
        ->and(queuedSummary()->results)->toBe([])
        ->and(queuedSummary()->resultsTruncated)->toBeFalse()
        ->and($touched)->toBeEmpty();
});

it('finalizes a run whose meta predates collect_results without querying the results table', function () {
    Schema::drop('solaris_batch_results');
    $run = SolarisBatchRun::start('act', null, null, 0, [], [RecordingHandler::class], true);
    $run->update(['meta' => ['userInput' => [], 'completionHandlers' => [RecordingHandler::class]]]);
    DB::enableQueryLog();

    (new FinalizeRun($run->id, 'act'))->handle();

    $touched = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'solaris_batch_results'));

    expect(queuedSummary()->results)->toBe([])
        ->and($touched)->toBeEmpty();
});

it('completes a tracked inline run without the results table when collection is off', function () {
    Schema::drop('solaris_batch_results');
    DB::enableQueryLog();

    $summary = AiGenerator::make()
        ->schema(queuedCollectSchema())
        ->inputRows(Rows::from(queuedCollectRows(2)))
        ->resultsTo(Handle::using(ValueRowHandler::class))
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => array_map(fn (int $i): array => ['_index' => $i, 'verdict' => 'v'], array_keys($batch)),
            'failed' => [],
        ]))
        ->runInline(Inline::make()->track());

    $touched = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'solaris_batch_results'));

    expect($summary->succeeded)->toBe(2)
        ->and($summary->results)->toBe([])
        ->and($touched)->toBeEmpty();
});

// ── Robustness: a failed summary query never fails the run ──────

/** Matches a reported QueryException from reading the results table (not from an insert). */
function summaryReadReported(): Closure
{
    return fn (QueryException $e): bool => str_starts_with(strtolower($e->getSql()), 'select')
        && str_contains($e->getSql(), 'solaris_batch_results');
}

it('completes a collecting queued run and runs its handlers when the results table read fails', function () {
    Exceptions::fake();
    Schema::drop('solaris_batch_results');
    fakeThreeCreatedRows();

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(3)
        ->and(queuedSummary()->results)->toBe([])
        ->and(queuedSummary()->resultsTruncated)->toBeFalse();

    Exceptions::assertReported(summaryReadReported());
});

it('returns a collecting tracked inline summary from memory when the results table read fails', function () {
    Exceptions::fake();
    Schema::drop('solaris_batch_results');
    config()->set('filament-solaris.batch_tracking.results.summary_limit', 2);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(queuedCollectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => array_map(fn (int $i): array => ['_index' => $i, 'name' => strtoupper($batch[$i]['name'])], array_keys($batch)),
            'failed' => [],
        ]))
        ->runInline(Inline::make()->track()->onCompletion([RecordingHandler::class]));

    expect($summary->succeeded)->toBe(3)
        ->and(SolarisBatchRun::find($summary->runId)->status)->toBe(BatchRunStatus::Completed)
        ->and($summary->results)->each->toBeInstanceOf(CollectedResult::class)
        ->and(array_map(fn (CollectedResult $r) => $r->index, $summary->results))->toBe([0, 1])
        ->and($summary->resultsTruncated)->toBeTrue()
        ->and(RecordingHandler::$received)->toHaveCount(1);

    Exceptions::assertReported(summaryReadReported());
});
