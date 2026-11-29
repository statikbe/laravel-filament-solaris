<?php

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterChunkWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingAfterWritten;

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

    RecordingAfterWritten::reset();
    RecordingAfterChunkWritten::reset();
    ThrowingAfterWritten::reset();
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** Echo every batch row back, upper-casing its name. */
function upperCaseEcho(): Closure
{
    return fn (array $batch): BatchResponse => BatchResponse::fromArray([
        'records' => array_map(
            fn (int $i): array => ['_index' => $i, 'name' => strtoupper($batch[$i]['name'])],
            array_keys($batch),
        ),
        'failed' => [],
    ]);
}

it('runs afterWritten per created row with identifier, model and source input', function () {
    $records = [];

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()->afterWritten(function (WrittenRecord $record) use (&$records): void {
            $records[] = $record;
        }))
        ->responseGenerator(upperCaseEcho())
        ->runInline();

    expect($records)->toHaveCount(2)
        ->and(array_map(fn (WrittenRecord $r) => $r->identifier, $records))->toBe([0, 1])
        ->and($records[0]->model)->toBeInstanceOf(SeedCategory::class)
        ->and($records[0]->model->name)->toBe('A')
        ->and($records[1]->model->name)->toBe('B')
        ->and($records[0]->input)->toBe(['name' => 'a'])
        ->and($records[0]->metadata)->toBe([]);
});

it('runs afterWritten on update with the live model as input', function () {
    $one = SeedCategory::create(['name' => 'old-1']);
    $two = SeedCategory::create(['name' => 'old-2']);
    $models = SeedCategory::query()->orderBy('id')->get();
    $records = [];

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from($models))
        ->resultsTo(Update::records()->afterWritten(function (WrittenRecord $record) use (&$records): void {
            $records[] = $record;
        }))
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['id' => $one->id, 'name' => 'new-1'], ['id' => $two->id, 'name' => 'new-2']],
            'failed' => [],
        ]))
        ->runInline();

    expect($records)->toHaveCount(2)
        ->and($records[0]->identifier)->toBe($one->id)
        ->and($records[0]->input)->toBe($models[0])
        ->and($records[0]->model)->toBe($models[0])
        ->and($records[0]->model->name)->toBe('new-1')
        ->and($records[1]->identifier)->toBe($two->id);
});

it('runs afterChunkWritten once per AI call', function () {
    $chunks = [];

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records()->afterChunkWritten(function (array $records) use (&$chunks): void {
            $chunks[] = $records;
        }))
        ->responseGenerator(upperCaseEcho())
        ->runInline();

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0])->toHaveCount(2)
        ->and($chunks[1])->toHaveCount(1)
        ->and($chunks[0][0])->toBeInstanceOf(WrittenRecord::class);
});

it('runs per-row hooks before the chunk hook', function () {
    $log = [];

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()
            ->afterWritten(function (WrittenRecord $record) use (&$log): void {
                $log[] = 'row:'.$record->identifier;
            })
            ->afterChunkWritten(function (array $records) use (&$log): void {
                $log[] = 'chunk:'.count($records);
            }))
        ->responseGenerator(upperCaseEcho())
        ->runInline();

    expect($log)->toBe(['row:0', 'row:1', 'chunk:2']);
});

it('runs hooks on a from-scratch create with input null', function () {
    $records = [];
    $chunks = [];

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records()
            ->afterWritten(function (WrittenRecord $record) use (&$records): void {
                $records[] = $record;
            })
            ->afterChunkWritten(function (array $written) use (&$chunks): void {
                $chunks[] = $written;
            }))
        ->prompt('seed')
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']],
            'failed' => [],
        ]))
        ->runInline();

    expect($records)->toHaveCount(2)
        ->and(array_map(fn (WrittenRecord $r) => $r->identifier, $records))->toBe([0, 1])
        ->and($records[0]->input)->toBeNull()
        ->and($records[1]->model->name)->toBe('B')
        ->and($chunks)->toHaveCount(1)
        ->and($chunks[0])->toHaveCount(2);
});

it('resolves a class-string hook from the container', function () {
    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()
            ->afterWritten(RecordingAfterWritten::class)
            ->afterChunkWritten(RecordingAfterChunkWritten::class))
        ->responseGenerator(upperCaseEcho())
        ->runInline();

    expect(RecordingAfterWritten::$received)->toHaveCount(2)
        ->and(RecordingAfterWritten::$received[0]->model->name)->toBe('A')
        ->and(RecordingAfterChunkWritten::$received)->toHaveCount(1)
        ->and(RecordingAfterChunkWritten::$received[0])->toHaveCount(2);
});

it('keeps the row succeeded and reports a hook_error when afterWritten throws', function () {
    Exceptions::fake();

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()->afterWritten(ThrowingAfterWritten::class))
        ->responseGenerator(upperCaseEcho())
        ->runInline();

    expect($summary->succeeded)->toBe(2)
        ->and($summary->hookErrors)->toBe(2)
        ->and($summary->failed)->toBe(0)
        ->and(SeedCategory::query()->count())->toBe(2);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'hook boom');
});

it('hands the sanitized model to afterWritten', function () {
    $records = [];

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'x']]))
        ->resultsTo(Create::records()->afterWritten(function (WrittenRecord $record) use (&$records): void {
            $records[] = $record;
        }))
        ->sanitize(new StripTagsSanitizer)
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'Clean <b>x</b>']],
            'failed' => [],
        ]))
        ->runInline();

    expect($records[0]->model->name)->toBe('Clean x');
});

it('persists hook errors for a tracked inline run', function () {
    Exceptions::fake();

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()->afterWritten(ThrowingAfterWritten::class))
        ->responseGenerator(upperCaseEcho())
        ->runInline(Inline::make()->track());

    $run = SolarisBatchRun::find($summary->runId);

    expect(SolarisBatchProblem::query()->where('type', 'hook_error')->count())->toBe(2)
        ->and($run->succeeded)->toBe(2)
        ->and($run->failed)->toBe(0);
});

it('persists counts for a tracked inline from-scratch run', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->prompt('seed')
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => null]],
            'failed' => [],
        ]))
        ->runInline(Inline::make()->track());

    $run = SolarisBatchRun::find($summary->runId);

    expect($run->succeeded)->toBe(1)
        ->and($run->failed)->toBe(1)
        ->and(SolarisBatchProblem::query()->where('type', 'failure')->count())->toBe(1);
});

it('rejects a second afterWritten on the same destination', function () {
    Create::records()->afterWritten(fn () => null)->afterWritten(fn () => null);
})->throws(InvalidArgumentException::class, 'AiGenerator: a results destination has one ->afterWritten() hook; it was already set.');

it('rejects a second afterChunkWritten on the same destination', function () {
    Update::records()->afterChunkWritten(fn () => null)->afterChunkWritten(fn () => null);
})->throws(InvalidArgumentException::class, 'AiGenerator: a results destination has one ->afterChunkWritten() hook; it was already set.');

it('rejects a class that does not implement AfterWritten', function () {
    Create::records()->afterWritten(RecordingAfterChunkWritten::class);
})->throws(InvalidArgumentException::class, 'AiGenerator: ->afterWritten() expects a Closure or a class implementing '.AfterWritten::class.'; got '.RecordingAfterChunkWritten::class.'.');

it('rejects an unknown class-string', function () {
    Create::records()->afterWritten('App\\Nope\\Missing');
})->throws(InvalidArgumentException::class, 'AiGenerator: ->afterWritten() expects a Closure or a class implementing '.AfterWritten::class.'; got App\\Nope\\Missing.');

it('rejects a class that does not implement AfterChunkWritten', function () {
    Update::records()->afterChunkWritten(RecordingAfterWritten::class);
})->throws(InvalidArgumentException::class, 'AiGenerator: ->afterChunkWritten() expects a Closure or a class implementing '.AfterChunkWritten::class.'; got '.RecordingAfterWritten::class.'.');

it('exposes the hooks through getters', function () {
    $hook = fn () => null;
    $create = Create::records()->afterWritten($hook)->afterChunkWritten(RecordingAfterChunkWritten::class);

    expect($create->getAfterWritten())->toBe($hook)
        ->and($create->getAfterChunkWritten())->toBe(RecordingAfterChunkWritten::class)
        ->and(Update::records()->getAfterWritten())->toBeNull();
});
