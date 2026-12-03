<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\HandlerTerminal;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\UuidSubject;

beforeEach(function () {
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->integer('weight')->default(0);
        $table->boolean('is_active')->default(true);
        $table->string('status')->default('draft');
        $table->integer('priority')->default(1);
        $table->timestamps();
    });

    Schema::create('uuid_subjects', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->string('name')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
    Schema::dropIfExists('uuid_subjects');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function collectVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => [
        'verdict' => $s->string()->required(),
    ];
}

/** Echo every batch row back, upper-casing its name, as `name` and `verdict`. */
function collectEcho(): Closure
{
    return fn (array $rows): array => [
        'records' => array_map(
            fn (array $row): array => ['_index' => $row['_index'], 'name' => strtoupper($row['name']), 'verdict' => 'ok-'.$row['name']],
            $rows,
        ),
        'failed' => [],
    ];
}

/** The same echo as a BatchProcessor response step. */
function collectBatchEcho(): Closure
{
    return fn (array $batch): BatchResponse => BatchResponse::fromArray([
        'records' => array_map(
            fn (int $i): array => ['_index' => $i, 'name' => strtoupper($batch[$i]['name']), 'verdict' => 'ok-'.$batch[$i]['name']],
            array_keys($batch),
        ),
        'failed' => [],
    ]);
}

/** @return array<int, array{name: string}> */
function collectRows(int $count): array
{
    return array_map(fn (int $i): array => ['name' => 'r'.$i], range(0, $count - 1));
}

function handlerCollector(Handle $handle, int $rows = 3, int $perCall = 2): AiGenerator
{
    EchoGeneratorFake::using(collectEcho());

    return AiGenerator::make()
        ->schema(collectVerdictSchema())
        ->inputRows(Rows::from(collectRows($rows))->perCall($perCall))
        ->resultsTo($handle);
}

/** @return array<int, SolarisBatchResult> */
function storedResults(): array
{
    return SolarisBatchResult::query()->orderBy('index')->get()->all();
}

// ── Write destinations ───────────────────────────────────────────

it('stores the created model as the subject of each row, with run-wide indexes in batched mode', function () {
    EchoGeneratorFake::using(collectEcho());

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(collectRows(3))->perCall(2))
        ->resultsTo(Create::records()->collectResults())
        ->runInline(Inline::make()->track());

    $results = storedResults();
    $models = SeedCategory::query()->orderBy('id')->get();

    expect($results)->toHaveCount(3)
        ->and(array_map(fn (SolarisBatchResult $r) => $r->index, $results))->toBe([0, 1, 2])
        ->and(array_map(fn (SolarisBatchResult $r) => $r->key, $results))->toBe([$summary->runId.':0', $summary->runId.':1', $summary->runId.':2'])
        ->and(array_map(fn (SolarisBatchResult $r) => $r->subject_id, $results))->toBe($models->map(fn ($m) => (string) $m->id)->all())
        ->and($results[0]->subject_type)->toBe((new SeedCategory)->getMorphClass())
        ->and($results[0]->value)->toBeNull()
        ->and($results[2]->subject->name)->toBe('R2')
        ->and($summary->succeeded)->toBe(3);
});

it('stores the updated model as the subject, indexed by input position whatever the AI order', function () {
    $one = SeedCategory::create(['name' => 'old-1']);
    $two = SeedCategory::create(['name' => 'old-2']);

    AiGenerator::fake([
        'records' => [['id' => $two->id, 'name' => 'new-2'], ['id' => $one->id, 'name' => 'new-1']],
        'failed' => [],
    ]);

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')->get()))
        ->resultsTo(Update::records()->collectResults())
        ->runInline(Inline::make()->track());

    $results = storedResults();

    expect($results)->toHaveCount(2)
        ->and($results[0]->subject_id)->toBe((string) $one->id)
        ->and($results[1]->subject_id)->toBe((string) $two->id)
        ->and($results[0]->subject->name)->toBe('new-1');
});

it('indexes a from-scratch create by the record position in the response', function () {
    AiGenerator::fake([
        'records' => [['_index' => 7, 'name' => 'A'], ['_index' => 9, 'name' => 'B']],
        'failed' => [],
    ]);

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records()->collectResults())
        ->prompt('seed')
        ->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->subject->name], storedResults()))
        ->toBe([[0, 'A'], [1, 'B']]);
});

it('collects one result per row in one-call-per-row mode', function () {
    EchoGeneratorFake::using(fn (array $rows): array => ['name' => strtoupper($rows[0]['name'])]);

    AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(collectRows(3))->onePerCall())
        ->resultsTo(Create::records()->collectResults())
        ->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->subject->name], storedResults()))
        ->toBe([[0, 'R0'], [1, 'R1'], [2, 'R2']]);
});

it('stores no result for a row that failed to write, and keeps results when a hook throws', function () {
    Exceptions::fake();

    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => null], ['_index' => 2, 'name' => 'C']],
        'failed' => [],
    ]);

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(collectRows(3)))
        ->resultsTo(Create::records()->collectResults()->afterWritten(function (WrittenRecord $record): void {
            throw new RuntimeException('hook broke');
        }))
        ->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->subject->name], storedResults()))
        ->toBe([[0, 'A'], [2, 'C']]);
});

// ── Per-row handlers ─────────────────────────────────────────────

it('stores a per-row handler return as a JSON value keyed like the RowResult', function () {
    $summary = handlerCollector(Handle::using(fn (RowResult $row): array => ['verdict' => $row->output['verdict'], 'at' => $row->index])->collectResults())
        ->runInline(Inline::make()->track());

    $results = storedResults();

    expect($results)->toHaveCount(3)
        ->and(array_map(fn (SolarisBatchResult $r) => $r->value, $results))->toBe([
            ['verdict' => 'ok-r0', 'at' => 0],
            ['verdict' => 'ok-r1', 'at' => 1],
            ['verdict' => 'ok-r2', 'at' => 2],
        ])
        ->and($results[2]->key)->toBe($summary->runId.':2')
        ->and($results[0]->subject_type)->toBeNull();
});

it('stores a model returned by a per-row handler as the subject', function () {
    handlerCollector(Handle::using(fn (RowResult $row): SeedCategory => SeedCategory::create(['name' => $row->output['verdict']]))->collectResults())
        ->runInline(Inline::make()->track());

    $results = storedResults();

    expect(array_map(fn (SolarisBatchResult $r) => $r->subject->name, $results))->toBe(['ok-r0', 'ok-r1', 'ok-r2'])
        ->and($results[0]->value)->toBeNull();
});

it('stores and resolves a UUID-keyed subject', function () {
    handlerCollector(Handle::using(fn (RowResult $row): UuidSubject => UuidSubject::create(['name' => $row->output['verdict']]))->collectResults(), rows: 1)
        ->runInline(Inline::make()->track());

    $result = storedResults()[0];
    $subject = UuidSubject::query()->sole();

    expect($result->subject_id)->toBe($subject->id)
        ->and($result->subject)->toBeInstanceOf(UuidSubject::class)
        ->and($result->subject->name)->toBe('ok-r0');
});

it('stores no result for a row whose handler threw', function () {
    Exceptions::fake();

    $summary = handlerCollector(Handle::using(function (RowResult $row): string {
        if ($row->index === 1) {
            throw new RuntimeException('nope');
        }

        return 'done-'.$row->index;
    })->collectResults())->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))->toBe([[0, 'done-0'], [2, 'done-2']])
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(1);
});

it('stores one result for a handler that succeeded on a retry', function () {
    Sleep::fake();
    $attempts = 0;

    handlerCollector(Handle::using(function (RowResult $row) use (&$attempts): string {
        if (++$attempts === 1) {
            throw new RuntimeException('again');
        }

        return 'attempt-'.$attempts;
    })->tries(2)->collectResults(), rows: 1)->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))->toBe([[0, 'attempt-2']]);
});

// ── Per-chunk handlers ───────────────────────────────────────────

it('spreads a bulk list in row order so each row gets its own model', function () {
    handlerCollector(Handle::bulk(fn (array $rows): array => array_map(
        fn (RowResult $row): SeedCategory => SeedCategory::create(['name' => $row->output['verdict']]),
        $rows,
    ))->collectResults())->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->subject->name], storedResults()))
        ->toBe([[0, 'ok-r0'], [1, 'ok-r1'], [2, 'ok-r2']]);
});

it('spreads a bulk Collection in row order so each row gets its own model', function () {
    handlerCollector(Handle::bulk(fn (array $rows) => collect($rows)->map(
        fn (RowResult $row): SeedCategory => SeedCategory::create(['name' => $row->output['verdict']]),
    ))->collectResults())->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->subject->name], storedResults()))
        ->toBe([[0, 'ok-r0'], [1, 'ok-r1'], [2, 'ok-r2']]);
});

it('spreads a bulk Collection keyed by index', function () {
    handlerCollector(Handle::bulk(fn (array $rows) => collect($rows)
        ->keyBy(fn (RowResult $row): int => $row->index)
        ->map(fn (RowResult $row): string => 'for-'.$row->index)
        ->reverse(),
    )->collectResults())->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))
        ->toBe([[0, 'for-0'], [1, 'for-1'], [2, 'for-2']]);
});

it('spreads a bulk array keyed by index, a missing row getting an empty result', function () {
    // perCall(2): the second chunk holds index 2 only; the first chunk answers for index 1 only.
    handlerCollector(Handle::bulk(function (array $rows): array {
        $last = end($rows);

        return [$last->index => 'for-'.$last->index];
    })->collectResults())->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))
        ->toBe([[0, null], [1, 'for-1'], [2, 'for-2']]);
});

it('spreads a bulk array keyed by RowResult key', function () {
    handlerCollector(Handle::bulk(fn (array $rows): array => array_reverse(array_combine(
        array_map(fn (RowResult $row): string => $row->key, $rows),
        array_map(fn (RowResult $row): array => ['n' => $row->index], $rows),
    )))->collectResults())->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))
        ->toBe([[0, ['n' => 0]], [1, ['n' => 1]], [2, ['n' => 2]]]);
});

it('spreads a short list whose keys are row indexes by index', function () {
    handlerCollector(Handle::bulk(fn (array $rows): array => [0 => 'a', 1 => 'b'])->collectResults(), rows: 3, perCall: 3)
        ->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))
        ->toBe([[0, 'a'], [1, 'b'], [2, null]]);
});

it('spreads a one-item list on a two-row first chunk onto row 0', function () {
    handlerCollector(Handle::bulk(fn (array $rows): array => [0 => 'x'])->collectResults(), rows: 2, perCall: 2)
        ->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))
        ->toBe([[0, 'x'], [1, null]]);
});

it('puts a wrong-length list whose keys are not row indexes whole on the first row of the chunk', function () {
    // perCall(3): the second chunk holds rows 3, 4, 5; keys 0 and 1 are none of them.
    handlerCollector(Handle::bulk(fn (array $rows): array => $rows[0]->index === 0
        ? array_map(fn (RowResult $row): int => $row->index, $rows)
        : ['a', 'b'])->collectResults(), rows: 6, perCall: 3)
        ->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))
        ->toBe([[0, 0], [1, 1], [2, 2], [3, ['a', 'b']], [4, null], [5, null]]);
});

it('puts a bulk array with unknown keys whole on the first row', function () {
    handlerCollector(Handle::bulk(fn (array $rows): array => ['total' => count($rows)])->collectResults(), rows: 2, perCall: 2)
        ->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))
        ->toBe([[0, ['total' => 2]], [1, null]]);
});

it('stores no results for a chunk whose bulk handler threw', function () {
    Exceptions::fake();
    $calls = 0;

    handlerCollector(Handle::bulk(function (array $rows) use (&$calls): array {
        if (++$calls === 1) {
            throw new RuntimeException('chunk broke');
        }

        return array_map(fn (RowResult $row): int => $row->index, $rows);
    })->collectResults())->runInline(Inline::make()->track());

    expect(array_map(fn (SolarisBatchResult $r) => [$r->index, $r->value], storedResults()))->toBe([[2, 2]]);
});

// ── Off by default / untracked ───────────────────────────────────

it('collects nothing and never touches the results table when collection is off', function () {
    Schema::drop('solaris_batch_results');
    DB::enableQueryLog();

    $handled = handlerCollector(Handle::using(fn (RowResult $row): string => 'x'))->runInline(Inline::make()->track());
    EchoGeneratorFake::using(collectEcho());

    $written = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(collectRows(2)))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    $touched = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'solaris_batch_results'));

    expect($handled->succeeded)->toBe(3)
        ->and($written->succeeded)->toBe(2)
        ->and($touched)->toBeEmpty();
});

it('defaults collection to off on every destination', function () {
    expect(Create::records()->collectsResults())->toBeFalse()
        ->and(Update::records()->collectsResults())->toBeFalse()
        ->and(Handle::using(fn () => null)->collectsResults())->toBeFalse()
        ->and(Create::records()->collectResults()->collectsResults())->toBeTrue()
        ->and(Handle::bulk(fn () => null)->collectResults()->collectResults(false)->collectsResults())->toBeFalse();
});

it('puts the chunk results on the outcome for an untracked run, keyed on the per-run prefix', function () {
    $sink = new InMemoryBatchSink;

    (new BatchProcessor('_index', collectBatchEcho(), new HandlerTerminal(Handle::using(fn (RowResult $row): string => $row->key)->collectResults(), 'uuid-1', null, []), $sink))
        ->process(collectRows(3), 2);

    expect(array_map(fn (CollectedResult $r) => [$r->index, $r->key, $r->value], $sink->results()))
        ->toBe([[0, 'uuid-1:0', 'uuid-1:0'], [1, 'uuid-1:1', 'uuid-1:1'], [2, 'uuid-1:2', 'uuid-1:2']]);
});

it('puts no results on the outcome when the write terminal does not collect', function () {
    $sink = new InMemoryBatchSink;

    (new BatchProcessor('_index', collectBatchEcho(), new RecordWriter(SeedCategory::class, RecordWriter::CREATE), $sink))
        ->process(collectRows(2), 2);

    expect($sink->succeeded())->toBe(2)
        ->and($sink->results())->toBe([]);
});
