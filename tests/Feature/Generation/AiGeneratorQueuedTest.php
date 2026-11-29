<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AfterWrittenWithDependency;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterChunkWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingAfterWritten;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingAfterWritten::reset();
    RecordingAfterChunkWritten::reset();
    ThrowingAfterWritten::reset();
    AfterWrittenWithDependency::reset();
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
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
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

    AiGenerateActionFake::fakeEach([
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

    AiGenerateActionFake::fakeEach([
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

    AiGenerateActionFake::activate([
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

    AiGenerateActionFake::fakeEach([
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

    AiGenerateActionFake::fakeEach([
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

    AiGenerateActionFake::activate([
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

    AiGenerateActionFake::fakeEach([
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

    AiGenerateActionFake::fakeEach([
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

    AiGenerateActionFake::fakeEach([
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
