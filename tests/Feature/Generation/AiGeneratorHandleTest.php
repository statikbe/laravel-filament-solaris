<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingRowHandler;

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

    RecordingRowHandler::reset();
    RecordingChunkHandler::reset();
    ThrowingRowHandler::reset();
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function verdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => [
        'verdict' => $s->string()->required(),
    ];
}

/** Echo every batch row back as a verdict of its name. */
function verdictEcho(): Closure
{
    return fn (array $batch): BatchResponse => BatchResponse::fromArray([
        'records' => array_map(
            fn (int $i): array => ['_index' => $i, 'verdict' => 'ok-'.$batch[$i]['name']],
            array_keys($batch),
        ),
        'failed' => [],
    ]);
}

/** @return array<int, array{name: string}> */
function namedRows(int $count): array
{
    return array_map(fn (int $i): array => ['name' => 'r'.$i], range(0, $count - 1));
}

it('hands each row to a per-row closure with a custom schema', function () {
    SolarisAgent::fake([[
        'records' => [['_index' => 0, 'verdict' => 'fine'], ['_index' => 1, 'verdict' => 'odd']],
        'failed' => [],
    ]]);
    $received = [];

    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(verdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->runInline();

    expect($received)->toHaveCount(2)
        ->and($received[0]->output)->toBe(['verdict' => 'fine'])
        ->and($received[0]->source)->toBe(['name' => 'a'])
        ->and($received[0]->index)->toBe(0)
        ->and($received[0]->attachments)->toBe([])
        ->and($received[1]->output)->toBe(['verdict' => 'odd'])
        ->and($received[1]->index)->toBe(1)
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(0);
});

it('hands each chunk to a bulk closure', function () {
    $chunks = [];

    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(3))->perCall(2))
        ->resultsTo(Handle::bulk(function (array $rows) use (&$chunks): void {
            $chunks[] = $rows;
        }))
        ->responseGenerator(verdictEcho())
        ->runInline();

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0])->toHaveCount(2)
        ->and($chunks[1])->toHaveCount(1)
        ->and(array_map(fn (RowResult $r) => $r->index, [...$chunks[0], ...$chunks[1]]))->toBe([0, 1, 2])
        ->and($chunks[1][0]->output)->toBe(['verdict' => 'ok-r2'])
        ->and($summary->succeeded)->toBe(3);
});

it('works with forModel and writes nothing', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']],
            'failed' => [],
        ]))
        ->runInline();

    expect(RecordingRowHandler::$received)->toHaveCount(2)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['name' => 'A'])
        ->and(RecordingRowHandler::$received[1]->output)->toBe(['name' => 'B'])
        ->and(SeedCategory::query()->count())->toBe(0)
        ->and($summary->succeeded)->toBe(2);
});

it('reports a per-row handler failure with the run-wide index', function () {
    Exceptions::fake();

    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(15))->perCall(10))
        ->resultsTo(Handle::using(function (RowResult $row): void {
            if ($row->index === 12) {
                throw new RuntimeException('bad row');
            }
        }))
        ->responseGenerator(verdictEcho())
        ->runInline(Inline::make()->track());

    $problem = SolarisBatchProblem::query()->where('type', 'failure')->sole();

    expect($summary->failed)->toBe(1)
        ->and($summary->succeeded)->toBe(14)
        ->and($problem->identifier)->toBe('12')
        ->and($problem->reason)->toBe('handler error: bad row');

    Exceptions::assertNothingReported();
});

it('fails the whole chunk when a bulk handler throws', function () {
    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(3))->perCall(2))
        ->resultsTo(Handle::bulk(function (array $rows): void {
            if (count($rows) === 2) {
                throw new RuntimeException('chunk down');
            }
        }))
        ->responseGenerator(verdictEcho())
        ->runInline(Inline::make()->track());

    $problems = SolarisBatchProblem::query()->where('type', 'failure')->orderBy('identifier')->get();

    expect($summary->failed)->toBe(2)
        ->and($summary->succeeded)->toBe(1)
        ->and($problems->pluck('identifier')->all())->toBe(['0', '1'])
        ->and($problems->pluck('reason')->unique()->all())->toBe(['handler error: chunk down']);
});

it('never hands AI-failed rows to the handler', function () {
    $received = [];

    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(3)))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row->index;
        }))
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'verdict' => 'ok']],
            'failed' => [['identifier' => '1', 'reason' => 'cannot judge']],
        ]))
        ->runInline();

    expect($received)->toBe([0])
        ->and($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(2);
});

it('hands sanitized output to the handler', function () {
    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->sanitize(new StripTagsSanitizer)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'verdict' => '<script>x</script><b>fine</b>']],
            'failed' => [],
        ]))
        ->runInline();

    expect(RecordingRowHandler::$received[0]->output['verdict'])->not->toContain('<')
        ->and(RecordingRowHandler::$received[0]->output['verdict'])->toContain('fine')
        ->and($summary->succeeded)->toBe(1);
});

it('runs a handler on generated rows with source null', function () {
    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->prompt('Invent two.')
        ->inputRows(Rows::generate(2))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['verdict' => 'one'], ['verdict' => 'two']],
            'failed' => [],
        ]))
        ->runInline();

    expect(RecordingRowHandler::$received)->toHaveCount(2)
        ->and(RecordingRowHandler::$received[0]->source)->toBeNull()
        ->and(RecordingRowHandler::$received[0]->index)->toBe(0)
        ->and(RecordingRowHandler::$received[1]->index)->toBe(1)
        ->and(RecordingRowHandler::$received[1]->output)->toBe(['verdict' => 'two'])
        ->and($summary->succeeded)->toBe(2);
});

it('generates one row when Handle has no inputRows', function () {
    SolarisAgent::fake([[
        'records' => [['_index' => 0, 'verdict' => 'solo']],
        'failed' => [],
    ]]);

    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->prompt('Invent one.')
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runInline();

    SolarisAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '1'));

    expect(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['verdict' => 'solo'])
        ->and(RecordingRowHandler::$received[0]->source)->toBeNull()
        ->and($summary->succeeded)->toBe(1);
});

it('uses one uuid key prefix and null runId on an untracked run', function () {
    AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(3))->perCall(2))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->responseGenerator(verdictEcho())
        ->runInline();

    $keys = array_map(fn (RowResult $r) => $r->key, RecordingRowHandler::$received);
    $prefixes = array_unique(array_map(fn (string $k) => explode(':', $k)[0], $keys));

    expect($prefixes)->toHaveCount(1)
        ->and(Str::isUuid($prefixes[0]))->toBeTrue()
        ->and($keys)->toBe([$prefixes[0].':0', $prefixes[0].':1', $prefixes[0].':2'])
        ->and(array_map(fn (RowResult $r) => $r->runId, RecordingRowHandler::$received))->toBe([null, null, null]);
});

it('uses the run id for key and runId on a tracked run and persists handler failures', function () {
    $summary = AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(2)))
        ->resultsTo(Handle::using(ThrowingRowHandler::class))
        ->responseGenerator(verdictEcho())
        ->runInline(Inline::make()->track());

    $run = SolarisBatchRun::find($summary->runId);

    expect($run)->not->toBeNull()
        ->and(ThrowingRowHandler::$calls)->toBe(2)
        ->and($run->failed)->toBe(2)
        ->and($run->succeeded)->toBe(0)
        ->and(SolarisBatchProblem::query()->where('type', 'failure')->pluck('reason')->unique()->all())
        ->toBe(['handler error: handler failed']);

    RecordingRowHandler::reset();

    $tracked = AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(2)))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->responseGenerator(verdictEcho())
        ->runInline(Inline::make()->track());

    expect(array_map(fn (RowResult $r) => $r->key, RecordingRowHandler::$received))
        ->toBe([$tracked->runId.':0', $tracked->runId.':1'])
        ->and(array_map(fn (RowResult $r) => $r->runId, RecordingRowHandler::$received))
        ->toBe([$tracked->runId, $tracked->runId]);
});

it('passes Rows userInput to RowResult', function () {
    AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(1))->userInput(['strict' => true]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->responseGenerator(verdictEcho())
        ->runInline();

    expect(RecordingRowHandler::$received[0]->userInput)->toBe(['strict' => true]);
});

it('requires a schema for Handle', function () {
    AiGenerator::make()
        ->inputRows(Rows::from(namedRows(1)))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runInline();
})->throws(InvalidArgumentException::class, 'AiGenerator: ->resultsTo(Handle::…) needs a response schema: ->forModel() or ->schema().');

it('still requires forModel for Create', function () {
    AiGenerator::make()
        ->schema(verdictSchema())
        ->inputRows(Rows::from(namedRows(1)))
        ->resultsTo(Create::records())
        ->runInline();
})->throws(InvalidArgumentException::class, 'AiGenerator: ->resultsTo(Create::records() | Update::records()) requires ->forModel().');
