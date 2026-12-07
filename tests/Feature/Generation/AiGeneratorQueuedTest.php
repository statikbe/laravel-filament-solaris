<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\RecordsSchemaBuilder;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AfterWrittenWithDependency;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterChunkWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingAfterWritten;

beforeEach(function () {
    AiGeneratorFake::reset();
    RecordingAfterWritten::reset();
    RecordingAfterChunkWritten::reset();
    ThrowingAfterWritten::reset();
    AfterWrittenWithDependency::reset();
    RecordingRowHandler::reset();
    RecordingChunkHandler::reset();
    foreach (solarisMigrationFiles() as $file) {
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
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

it('returns the run handle and dispatches one ProcessChunkJob per chunk', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->eventSource('headless-queued')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->runQueued();

    expect($run)->toBeInstanceOf(SolarisBatchRun::class)
        ->and($run->action_name)->toBe('headless-queued')
        ->and($run->status)->toBe(BatchRunStatus::Processing)
        ->and($run->total)->toBe(3);

    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 2
        && $batch->jobs->every(fn ($job) => $job instanceof ProcessChunkJob));
});

it('end-to-end: runQueued() processes the batch and completes the run (sync queue)', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a'], ['_index' => 1, 'name' => 'B', 'slug' => 'b']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C', 'slug' => 'c']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('headless-queued')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->runQueued();

    expect(SeedCategory::count())->toBe(3)
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(3);
});

it('sanitizes records on the queued worker (class sanitizer travels in the config)', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'Hi <script>x</script>', 'slug' => 'a']], 'failed' => []],
    ]);

    AiGenerator::make()
        ->eventSource('q-sanitize')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->sanitize(new StripTagsSanitizer)
        ->runQueued();

    expect(SeedCategory::query()->value('name'))->toBe('Hi x');
});

it('rejects a closure sanitizer on runQueued() — it cannot serialise to the worker', function () {
    expect(fn () => AiGenerator::make()
        ->eventSource('q-bad')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->sanitize(fn (string $v): string => $v)
        ->runQueued())
        ->toThrow(RuntimeException::class, 'serialis');
});

it('dispatches a from-scratch queued single call (no source)', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'Seeded', 'slug' => 'seeded']],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->eventSource('headless-seed')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(1))
        ->prompt('Generate a category')
        ->resultsTo(Create::records())
        ->runQueued();

    expect(SeedCategory::where('name', 'Seeded')->exists())->toBeTrue()
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed);
});

it('runs a class afterWritten hook on the worker with the plain-array descriptor as input', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    AiGenerator::make()
        ->eventSource('q-hook')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()->afterWritten(RecordingAfterWritten::class))
        ->runQueued();

    $received = RecordingAfterWritten::$received;

    expect($received)->toHaveCount(2)
        ->and(array_map(fn (WrittenRecord $r) => $r->identifier, $received))->toBe([0, 1])
        ->and($received[0]->input)->toBe(['name' => 'a'])
        ->and($received[0]->model)->toBeInstanceOf(SeedCategory::class)
        ->and($received[0]->model->name)->toBe('A')
        ->and($received[0]->metadata)->toBe([]);
});

it('runs afterChunkWritten on the worker once per chunk', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);

    AiGenerator::make()
        ->eventSource('q-chunk-hook')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records()->afterChunkWritten(RecordingAfterChunkWritten::class))
        ->runQueued();

    expect(RecordingAfterChunkWritten::$received)->toHaveCount(2)
        ->and(RecordingAfterChunkWritten::$received[0])->toHaveCount(2)
        ->and(RecordingAfterChunkWritten::$received[1])->toHaveCount(1);
});

it('runs hooks on a queued from-scratch create', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'One'], ['_index' => 1, 'name' => 'Two']],
        'failed' => [],
    ]);

    AiGenerator::make()
        ->eventSource('q-seed-hook')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->prompt('Generate categories')
        ->resultsTo(Create::records()
            ->afterWritten(RecordingAfterWritten::class)
            ->afterChunkWritten(RecordingAfterChunkWritten::class))
        ->runQueued();

    expect(SeedCategory::count())->toBe(2)
        ->and(RecordingAfterWritten::$received)->toHaveCount(2)
        ->and(RecordingAfterWritten::$received[0]->input)->toBeNull()
        ->and(RecordingAfterWritten::$received[1]->input)->toBeNull()
        ->and(RecordingAfterChunkWritten::$received)->toHaveCount(1)
        ->and(RecordingAfterChunkWritten::$received[0])->toHaveCount(2);
});

it('leaves a deleted update target out of afterChunkWritten', function () {
    $one = SeedCategory::create(['name' => 'old-1']);
    $two = SeedCategory::create(['name' => 'old-2']);

    Bus::fake();

    $run = AiGenerator::make()
        ->eventSource('q-deleted')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')->get()))
        ->resultsTo(Update::records()->afterChunkWritten(RecordingAfterChunkWritten::class))
        ->runQueued();

    $job = null;
    Bus::assertBatched(function ($batch) use (&$job): bool {
        $job = $batch->jobs->first();

        return $batch->jobs->count() === 1;
    });

    $two->delete();

    AiGenerator::fakeEach([
        ['records' => [['id' => $one->id, 'name' => 'new-1'], ['id' => $two->id, 'name' => 'new-2']], 'failed' => []],
    ]);

    $job->handle();

    $failures = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->where('type', 'failure')->get();

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->identifier)->toBe((string) $two->id)
        ->and(RecordingAfterChunkWritten::$received)->toHaveCount(1)
        ->and(RecordingAfterChunkWritten::$received[0])->toHaveCount(1)
        ->and(RecordingAfterChunkWritten::$received[0][0]->identifier)->toBe($one->id)
        ->and(RecordingAfterChunkWritten::$received[0][0]->model->name)->toBe('new-1');
});

it('resolves a hook with constructor dependencies on the worker', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    AiGenerator::make()
        ->eventSource('q-di-hook')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()->afterWritten(AfterWrittenWithDependency::class))
        ->runQueued();

    expect(AfterWrittenWithDependency::$received)->toHaveCount(2)
        ->and(AfterWrittenWithDependency::$received[0])->toBe([0, config('app.name')]);
});

it('records a hook_error problem on the worker and keeps counters', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-hook-error')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()->afterWritten(ThrowingAfterWritten::class))
        ->runQueued();

    expect(SeedCategory::count())->toBe(2)
        ->and(ThrowingAfterWritten::$calls)->toBe(2)
        ->and($run->refresh()->succeeded)->toBe(2)
        ->and(SolarisBatchProblem::query()->where('batch_run_id', $run->id)->where('type', 'hook_error')->count())->toBe(2)
        ->and(SolarisBatchProblem::query()->where('batch_run_id', $run->id)->where('type', 'failure')->count())->toBe(0);
});

it('rejects a closure afterWritten hook on runQueued()', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-closure-hook')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()
            ->afterWritten(fn (WrittenRecord $r) => null)
            ->afterChunkWritten(fn (array $r) => null))
        ->runQueued())
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure afterWritten hook to the worker — use a class implementing AfterWritten, or run inline.');

    Bus::assertNothingBatched();
});

it('rejects a closure afterChunkWritten hook on runQueued()', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-closure-chunk-hook')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()
            ->afterWritten(RecordingAfterWritten::class)
            ->afterChunkWritten(fn (array $r) => null))
        ->runQueued())
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure afterChunkWritten hook to the worker — use a class implementing AfterChunkWritten, or run inline.');

    Bus::assertNothingBatched();
});

it('reports the closure sanitizer before a closure hook', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-closure-both')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()->afterWritten(fn (WrittenRecord $r) => null))
        ->sanitize(fn (string $v): string => $v)
        ->runQueued())
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure sanitizer to the worker');

    Bus::assertNothingBatched();
});

// ── Handle destinations (spec 52) ────────────────────────────────

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function queuedVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => [
        'verdict' => $s->string()->required(),
    ];
}

it('runs a class row handler on the worker', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-handle-row')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->userInput(['tone' => 'dry']))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $received = RecordingRowHandler::$received;

    expect($received)->toHaveCount(2)
        ->and($received[0])->toBeInstanceOf(RowResult::class)
        ->and($received[0]->source)->toBe(['name' => 'a'])
        ->and($received[1]->source)->toBe(['name' => 'b'])
        ->and($received[0]->output)->toBe(['name' => 'A'])
        ->and($received[0]->index)->toBe(0)
        ->and($received[1]->index)->toBe(1)
        ->and($received[0]->key)->toBe($run->id.':0')
        ->and($received[1]->key)->toBe($run->id.':1')
        ->and($received[0]->runId)->toBe($run->id)
        ->and($received[0]->userInput)->toBe(['tone' => 'dry'])
        ->and(SeedCategory::count())->toBe(0)
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(2);
});

it('runs a class chunk handler once per chunk on the worker', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'A'], ['_index' => 1, 'verdict' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'C']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-handle-chunk')
        ->schema(queuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::bulk(RecordingChunkHandler::class))
        ->runQueued();

    $received = RecordingChunkHandler::$received;

    expect($received)->toHaveCount(2)
        ->and($received[0])->toHaveCount(2)
        ->and($received[1])->toHaveCount(1)
        ->and($received[1][0]->output)->toBe(['verdict' => 'C'])
        ->and($received[1][0]->source)->toBe(['name' => 'c'])
        ->and($run->refresh()->succeeded)->toBe(3);
});

it('carries run-wide indexes across queued chunks', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'A'], ['_index' => 1, 'verdict' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'C']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-handle-index')
        ->schema(queuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    expect(array_map(fn (RowResult $r) => $r->index, RecordingRowHandler::$received))->toBe([0, 1, 2])
        ->and(array_map(fn (RowResult $r) => $r->key, RecordingRowHandler::$received))
        ->toBe([$run->id.':0', $run->id.':1', $run->id.':2']);
});

it('sends the resolved custom schema to the worker', function () {
    config()->set('queue.default', 'sync');

    SolarisAgent::fake([[
        'records' => [['_index' => 0, 'verdict' => 'ok']],
        'failed' => [],
    ]]);

    AiGenerator::make()
        ->eventSource('q-handle-schema')
        ->schema(queuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $toJson = fn (array $map): string => json_encode(array_map(fn ($type) => $type->toArray(), $map));
    $factory = new JsonSchemaTypeFactory;
    $inline = (new RecordsSchemaBuilder)->buildFromProperties($factory, queuedVerdictSchema()($factory), '_index');

    $workerSchema = null;
    SolarisAgent::assertPrompted(function ($prompt) use (&$workerSchema): bool {
        $workerSchema = $prompt->agent->schema(new JsonSchemaTypeFactory);

        return true;
    });

    expect($toJson($workerSchema))->toBe($toJson($inline))
        ->and(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['verdict' => 'ok']);
});

it('runs a custom-schema handler run without a model class', function () {
    Bus::fake();

    AiGenerator::make()
        ->eventSource('q-handle-no-model')
        ->schema(queuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $job = null;
    Bus::assertBatched(function ($batch) use (&$job): bool {
        $job = $batch->jobs->first();

        return $batch->jobs->count() === 1;
    });

    expect($job->config->modelClass)->toBeNull()
        ->and($job->config->writeTerminal)->toBeNull()
        ->and($job->config->handler)->toBe(RecordingRowHandler::class)
        ->and($job->config->handlerPerChunk)->toBeFalse()
        ->and(array_keys($job->config->customSchema))->toBe(['verdict']);

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []],
    ]);

    $job->handle();

    expect(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['verdict' => 'ok']);
});

it('runs a handler on a queued from-scratch run with positional indexes', function () {
    config()->set('queue.default', 'sync');

    AiGenerator::fake([
        'records' => [['_index' => 5, 'verdict' => 'one'], ['_index' => 5, 'verdict' => 'two']],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-handle-seed')
        ->schema(queuedVerdictSchema())
        ->inputRows(Rows::generate(2))
        ->prompt('Invent two.')
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    expect(array_map(fn (RowResult $r) => $r->index, RecordingRowHandler::$received))->toBe([0, 1])
        ->and(RecordingRowHandler::$received[0]->source)->toBeNull()
        ->and(RecordingRowHandler::$received[1]->key)->toBe($run->id.':1');
});

it('rejects a closure handler on runQueued()', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-closure-handler')
        ->schema(queuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn (RowResult $r) => null))
        ->runQueued())
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure handler to the worker — use a class implementing RowHandler (or ChunkHandler for Handle::bulk()), or run inline.');

    Bus::assertNothingBatched();
    expect(SolarisBatchRun::count())->toBe(0);
});

it('checks the closure sanitizer before the handler guard', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-closure-sanitizer-handler')
        ->schema(queuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::bulk(fn (array $rows) => null))
        ->sanitize(fn (string $v): string => $v)
        ->runQueued())
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure sanitizer to the worker');

    Bus::assertNothingBatched();
});

it('does not send userInput to the worker for a write-back run', function () {
    Bus::fake();

    AiGenerator::make()
        ->eventSource('q-create-user-input')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']])->userInput(['tone' => 'dry']))
        ->resultsTo(Create::records())
        ->runQueued();

    $job = null;
    Bus::assertBatched(function ($batch) use (&$job): bool {
        $job = $batch->jobs->first();

        return true;
    });

    expect($job->config->userInput)->toBe([])
        ->and($job->config->handler)->toBeNull()
        ->and($job->config->customSchema)->toBeNull();
});

it('flags the bare message of a failed from-scratch AI call on the queue as an error, and an AI-reported failure not', function () {
    config()->set('queue.default', 'sync');
    config()->set('app.debug', false);

    AiGenerator::fakeError('provider at 10.0.0.7 refused');

    $failed = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(1))
        ->prompt('Generate a category')
        ->resultsTo(Create::records())
        ->runQueued();

    $problem = SolarisBatchProblem::query()->where('batch_run_id', $failed->id)->sole();

    expect($problem->reason)->toContain('10.0.0.7')
        ->and($problem->is_error)->toBeTrue()
        ->and($problem->displayReason())->toBe((string) filament_solaris_trans('reviews.page.problem_error'));

    AiGeneratorFake::reset();
    AiGenerator::fake(['records' => [], 'failed' => [['identifier' => 'line 1', 'reason' => 'not a category']]]);

    $reported = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(1))
        ->prompt('Generate a category')
        ->resultsTo(Create::records())
        ->runQueued();

    $problem = SolarisBatchProblem::query()->where('batch_run_id', $reported->id)->sole();

    expect($problem->is_error)->toBeFalse()
        ->and($problem->displayReason())->toBe('not a category');
});
