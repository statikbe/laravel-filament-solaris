<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingRowHandler::reset();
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

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function perRowQueuedSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

/** @return array<int, ProcessChunkJob> */
function perRowBatchedJobs(): array
{
    $jobs = [];
    Bus::assertBatched(function ($batch) use (&$jobs): bool {
        $jobs = $batch->jobs->all();

        return true;
    });

    return $jobs;
}

it('dispatches one job per row', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->eventSource('q-each')
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
        ->resultsTo(Create::records())
        ->runQueued();

    $jobs = perRowBatchedJobs();

    expect($run->total)->toBe(3)
        ->and($jobs)->toHaveCount(3)
        ->and(array_map(fn (ProcessChunkJob $job) => $job->chunkOffset, $jobs))->toBe([0, 1, 2])
        ->and(array_map(fn (ProcessChunkJob $job) => $job->rowDescriptors, $jobs))->toBe([[['name' => 'a']], [['name' => 'b']], [['name' => 'c']]])
        ->and($jobs[0]->config->onePerCall)->toBeTrue()
        ->and($jobs[1]->prompt)->toContain('## Record')
        ->and($jobs[1]->prompt)->not->toContain('## Records')
        ->and($jobs[1]->prompt)->toContain('b');
});

it('runs one call per row end-to-end and completes the run', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::fakeEach([['name' => 'A'], ['name' => 'B']]);

    $run = AiGenerator::make()
        ->eventSource('q-each-e2e')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall())
        ->resultsTo(Create::records())
        ->runQueued();

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B'])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(2);

    AiGenerateActionFake::getInstance()->assertCalledTimes(2);
    AiGenerateActionFake::getInstance()->assertCalledWithBatch(fn (array $batch) => $batch === [['name' => 'b']]);
});

it('rehydrates the row files on the worker', function () {
    config()->set('queue.default', 'sync');

    $runFile = Document::fromString('rules', 'text/plain');
    $docs = ['a' => Document::fromString('pdf-a', 'application/pdf'), 'b' => Document::fromString('pdf-b', 'application/pdf')];

    AiGenerateActionFake::fakeEach([['verdict' => 'x'], ['verdict' => 'y']]);

    AiGenerator::make()
        ->eventSource('q-each-files')
        ->schema(perRowQueuedSchema())
        ->attachments([$runFile])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])
            ->onePerCall()
            ->attachments(fn (array $row) => $docs[$row['name']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $toArrays = fn (array $files): array => array_map(fn (File $f) => $f->toArray(), $files);
    $received = RecordingRowHandler::$received;

    expect($received)->toHaveCount(2)
        ->and(array_map(fn (RowResult $r) => $r->index, $received))->toBe([0, 1])
        ->and(array_map(fn (RowResult $r) => $r->output, $received))->toBe([['verdict' => 'x'], ['verdict' => 'y']])
        ->and($toArrays($received[0]->attachments))->toBe($toArrays([$docs['a']]))
        ->and($toArrays($received[1]->attachments))->toBe($toArrays([$docs['b']]));

    AiGenerateActionFake::getInstance()->assertCalledWithAttachments(
        fn (array $files): bool => $toArrays($files) === $toArrays([$runFile, $docs['b']]),
    );
});

it('updates each model on the worker without an identifier echo', function () {
    $first = SeedCategory::create(['name' => 'one']);
    $second = SeedCategory::create(['name' => 'two']);

    Bus::fake();

    AiGenerator::make()
        ->eventSource('q-each-update')
        ->forModel(SeedCategory::class)
        ->only(['slug'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')->get())->onePerCall())
        ->resultsTo(Update::records())
        ->runQueued();

    $jobs = perRowBatchedJobs();

    expect(array_map(fn (ProcessChunkJob $job) => $job->rowDescriptors, $jobs))
        ->toBe([[['id' => $first->id]], [['id' => $second->id]]]);

    AiGenerateActionFake::fakeEach([['slug' => 'first'], ['slug' => 'second']]);

    foreach ($jobs as $job) {
        $job->handle();
    }

    expect($first->refresh()->slug)->toBe('first')
        ->and($second->refresh()->slug)->toBe('second');
});

it('records a local-path row as failed and dispatches the rest', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->eventSource('q-each-local')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])
            ->onePerCall()
            ->attachments(fn (array $row) => $row['name'] === 'b'
                ? Document::fromPath('/tmp/b.pdf')
                : Document::fromString('pdf', 'application/pdf')))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $jobs = perRowBatchedJobs();
    $problem = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->sole();

    expect(array_map(fn (ProcessChunkJob $job) => $job->chunkOffset, $jobs))->toBe([0, 2])
        ->and($jobs[0]->rowAttachments)->toHaveCount(1)
        ->and($jobs[0]->attachments)->toBe([])
        ->and($run->refresh()->failed)->toBe(1)
        ->and($problem->type)->toBe('failure')
        ->and($problem->identifier)->toBe('1')
        ->and($problem->reason)->toStartWith('attachments error: ')
        ->and($problem->reason)->toContain('local filesystem path');
});

it('records a throwing attachments closure as a failed row', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->eventSource('q-each-throw')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])
            ->onePerCall()
            ->attachments(fn (array $row) => $row['name'] === 'a'
                ? throw new RuntimeException('no pdf')
                : []))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $jobs = perRowBatchedJobs();
    $problem = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->sole();

    expect(array_map(fn (ProcessChunkJob $job) => $job->chunkOffset, $jobs))->toBe([1])
        ->and($problem->identifier)->toBe('0')
        ->and($problem->reason)->toBe('attachments error: no pdf')
        ->and($run->refresh()->failed)->toBe(1);
});

it('finalises the run when every row fails at dispatch', function () {
    Bus::fake();
    Event::fake([SolarisBatchCompleted::class]);

    $run = AiGenerator::make()
        ->eventSource('q-each-all-fail')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])
            ->onePerCall()
            ->attachments(fn () => throw new RuntimeException('no pdf')))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    Bus::assertNothingBatched();
    Event::assertDispatched(SolarisBatchCompleted::class, fn (SolarisBatchCompleted $e) => $e->runId === $run->id);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->failed)->toBe(2)
        ->and($run->succeeded)->toBe(0)
        ->and(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->failed)->toBe(2)
        ->and(RecordingHandler::$received[0]->queued)->toBeTrue();
});

it('still aborts on a run-level local attachment', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-each-run-local')
        ->schema(perRowQueuedSchema())
        ->attachments([Document::fromPath('/tmp/rules.pdf')])
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued())
        ->toThrow(RuntimeException::class, 'local filesystem path');

    Bus::assertNothingBatched();
});

it('sends the custom schema without an envelope to the worker', function () {
    config()->set('queue.default', 'sync');

    SolarisAgent::fake([['verdict' => 'ok']]);

    $rowFile = Document::fromString('pdf-a', 'application/pdf');

    AiGenerator::make()
        ->eventSource('q-each-schema')
        ->prompt('Judge it.')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall()->attachments(fn () => [$rowFile]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $toJson = fn (array $map): string => json_encode(array_map(fn ($type) => $type->toArray(), $map));
    $factory = new JsonSchemaTypeFactory;

    $workerSchema = null;
    $workerFiles = null;
    $workerPrompt = null;
    SolarisAgent::assertPrompted(function ($prompt) use (&$workerSchema, &$workerFiles, &$workerPrompt): bool {
        $workerSchema = $prompt->agent->schema(new JsonSchemaTypeFactory);
        $workerFiles = $prompt->attachments->all();
        $workerPrompt = $prompt->prompt;

        return true;
    });

    expect($toJson($workerSchema))->toBe($toJson(perRowQueuedSchema()($factory)))
        ->and(array_map(fn (File $f) => $f->toArray(), $workerFiles))->toBe([$rowFile->toArray()])
        ->and($workerPrompt)->toContain('Judge it.')
        ->and($workerPrompt)->not->toContain('_index')
        ->and(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['verdict' => 'ok']);
});

it('sends the forModel property map without an envelope to the worker', function () {
    config()->set('queue.default', 'sync');

    SolarisAgent::fake([['name' => 'A', 'slug' => 'a']]);

    AiGenerator::make()
        ->eventSource('q-each-model-schema')
        ->forModel(SeedCategory::class)
        ->only(['name', 'slug'])
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runQueued();

    $workerSchema = null;
    SolarisAgent::assertPrompted(function ($prompt) use (&$workerSchema): bool {
        $workerSchema = $prompt->agent->schema(new JsonSchemaTypeFactory);

        return true;
    });

    expect(array_keys($workerSchema))->toBe(['name', 'slug'])
        ->and(SeedCategory::query()->value('slug'))->toBe('a');
});

it('treats an empty response as a valid result on the worker', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::fakeEach([[]]);

    $run = AiGenerator::make()
        ->eventSource('q-each-empty')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    expect(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->output)->toBe([])
        ->and($run->refresh()->succeeded)->toBe(1);
});

it('fails only the row whose AI call errors on the worker', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::activateError('provider down');

    $run = AiGenerator::make()
        ->eventSource('q-each-error')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    $problem = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->sole();

    expect($problem->reason)->toBe('AI call error: provider down')
        ->and($problem->identifier)->toBe('0')
        ->and($run->refresh()->failed)->toBe(1)
        ->and($run->status)->toBe(BatchRunStatus::Completed);
});

it('leaves no run row behind when a run-level attachment aborts', function () {
    expect(fn () => AiGenerator::make()
        ->eventSource('q-each-run-local-2')
        ->schema(perRowQueuedSchema())
        ->attachments([Document::fromPath('/tmp/rules.pdf')])
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued())
        ->toThrow(RuntimeException::class);

    expect(SolarisBatchRun::query()->count())->toBe(0);
});

it('aborts before creating a run when a row prompt throws', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-each-bad-prompt')
        ->prompt(fn (array $rows): string => $rows[0]['name'] === 'b' ? throw new RuntimeException('bad prompt') : 'Check.')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall())
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued())
        ->toThrow(RuntimeException::class, 'bad prompt');

    Bus::assertNothingBatched();

    expect(SolarisBatchRun::query()->count())->toBe(0);
});

it('counts dispatch-time failures with the worker results on a sync run', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::fakeEach([['verdict' => 'x'], ['verdict' => 'y']]);

    $run = AiGenerator::make()
        ->eventSource('q-each-mixed')
        ->schema(perRowQueuedSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])
            ->onePerCall()
            ->attachments(fn (array $row) => $row['name'] === 'b'
                ? Document::fromPath('/tmp/b.pdf')
                : Document::fromString('pdf', 'application/pdf')))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    $run->refresh();

    expect($run->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(2)
        ->and($run->failed)->toBe(1)
        ->and(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->succeeded)->toBe(2)
        ->and(RecordingHandler::$received[0]->failed)->toBe(1)
        ->and(RecordingHandler::$received[0]->status)->toBe(BatchRunStatus::Completed);
});
