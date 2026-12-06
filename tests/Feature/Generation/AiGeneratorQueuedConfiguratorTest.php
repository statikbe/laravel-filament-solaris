<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Prompts\AgentPrompt;
use PHPUnit\Framework\AssertionFailedError;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\LookupTool;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 60, decision 3: a plain ->runQueued() with ->reviewUsing() rebuilds the
 * generator on the worker and applies the configurator, so tools reach the
 * agent and closures it restores (handler, sanitizer, write hooks) are used.
 */

beforeEach(function () {
    AiGeneratorFake::reset();
    RecordingRowHandler::reset();
    RecordingAfterWritten::reset();
    RecordingStagedRunConfigurator::reset();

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
        $table->text('description')->nullable();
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
    AiGeneratorFake::reset();
    RecordingStagedRunConfigurator::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function configuredVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

function promptHasLookupTool(AgentPrompt $prompt): bool
{
    return collect($prompt->tools ?? [...$prompt->agent->tools()])->contains(fn ($tool) => $tool instanceof LookupTool);
}

/** Assert every prompt the fake received carried the LookupTool. */
function assertEveryPromptHasTools(): void
{
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => promptHasLookupTool($prompt));

    expect(fn () => AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => ! promptHasLookupTool($prompt)))
        ->toThrow(AssertionFailedError::class);
}

/**
 * The job dispatched by a Bus::fake()'d run, with its config changed.
 *
 * @param  array<string, mixed>  $changes
 */
function retamperedJob(array $changes, ?string $runId = null): ProcessChunkJob
{
    $job = null;
    Bus::assertBatched(function ($batch) use (&$job, $runId): bool {
        $first = $batch->jobs->first();

        if ($job === null && ($runId === null || $first->config->runId === $runId)) {
            $job = $first;
        }

        return true;
    });

    $config = new BatchRunConfig(...[...get_object_vars($job->config), ...$changes]);

    return new ProcessChunkJob($config, $job->prompt, $job->rowDescriptors, $job->attachments, $job->chunkOffset, $job->rowAttachments);
}

// ── Tools reach the agent ────────────────────────────────────────

it('sends the configurator\'s tools on every chunk of a queued run', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->tools([new LookupTool]);

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Name them.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->tools([new LookupTool])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B', 'C'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(RecordingStagedRunConfigurator::$configuredRuns)->toBe([$run->id, $run->id])
        // A plain queued run is not a review: no review meta on it.
        ->and($run->fresh()->meta)->not->toHaveKey('review');

    AiGenerator::assertCalledTimes(2);
    assertEveryPromptHasTools();
});

it('sends the configurator\'s tools on every job of a one-call-per-row queued run', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->tools([new LookupTool]);

    AiGenerator::fakeEach([['name' => 'A'], ['name' => 'B']]);

    AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall())
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B']);

    AiGenerator::assertCalledTimes(2);
    assertEveryPromptHasTools();
});

it('sends the configurator\'s tools on a from-scratch queued run', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->tools([new LookupTool]);

    AiGenerator::fake(['records' => [['name' => 'A']], 'failed' => []]);

    AiGenerator::make()
        ->prompt('Invent one.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['A']);
    assertEveryPromptHasTools();
});

it('still drops tools on a queued run without a configurator', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->tools([new LookupTool])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runQueued();

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['A']);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => ! promptHasLookupTool($prompt));
});

// ── Closures restored by the configurator ────────────────────────

it('uses the handler class and closure sanitizer the configurator restores', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator
        ->sanitize(fn (string $value): string => strtoupper($value))
        ->resultsTo(Handle::using(RecordingRowHandler::class));

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'fine']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'meh']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(configuredVerdictSchema())
        ->sanitize(fn (string $value): string => strtoupper($value))
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::using(fn (RowResult $row) => throw new LogicException('the original closure never runs on the worker')))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect(array_map(fn (RowResult $row): array => [$row->index, $row->output], RecordingRowHandler::$received))
        ->toBe([[0, ['verdict' => 'OK']], [1, ['verdict' => 'FINE']], [2, ['verdict' => 'MEH']]])
        ->and(collect(RecordingRowHandler::$received)->pluck('runId')->unique()->all())->toBe([$run->id])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->fresh()->succeeded)->toBe(3);
});

it('uses a closure afterWritten hook the configurator restores, with the class sanitizer kept', function () {
    $written = [];
    RecordingStagedRunConfigurator::$configure = function (AiGenerator $generator) use (&$written): AiGenerator {
        return $generator->resultsTo(Create::records()->afterWritten(function (WrittenRecord $record) use (&$written): void {
            $written[] = $record->model->name;
        }));
    };

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => '<b>A</b>']], 'failed' => []]);

    AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->sanitize(new StripTagsSanitizer)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()->afterWritten(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect($written)->toBe(['A'])
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['A']);
});

it('keeps a class handler when the configurator only adds tools', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->tools([new LookupTool]);

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    AiGenerator::make()
        ->prompt('Check.')
        ->schema(configuredVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['verdict' => 'ok']);
    assertEveryPromptHasTools();
});

it('fails the job when the configurator does not restore a closure handler', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(configuredVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn (RowResult $row) => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    expect(fn () => retamperedJob([])->handle())->toThrow(InvalidArgumentException::class, 'must restore it with ->resultsTo()');

    expect($run->fresh()->failed)->toBe(1)
        ->and(SolarisBatchProblem::query()->pluck('reason')->first())->toContain('must restore it with ->resultsTo()');
    AiGenerator::assertNotCalled();
});

// ── The closure guards ───────────────────────────────────────────

it('accepts closures on runQueued() with a configurator', function (Closure $configure) {
    Bus::fake();

    $generator = AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->reviewUsing(RecordingStagedRunConfigurator::class);

    $run = $configure($generator)->runQueued();

    expect($run->status)->toBe(BatchRunStatus::Processing);
    Bus::assertBatchCount(1);
})->with([
    'closure sanitizer' => [fn (AiGenerator $g) => $g->sanitize(fn (string $v): string => $v)->resultsTo(Create::records())],
    'closure afterWritten' => [fn (AiGenerator $g) => $g->resultsTo(Create::records()->afterWritten(fn () => null))],
    'closure afterChunkWritten' => [fn (AiGenerator $g) => $g->resultsTo(Create::records()->afterChunkWritten(fn () => null))],
    'closure handler' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(fn () => null))],
    'closure retryWhen' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(RecordingRowHandler::class)->retryWhen(fn () => false))],
]);

it('keeps the closure guards on runQueued() without a configurator', function (Closure $configure, string $message) {
    Bus::fake();

    $generator = AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]));

    expect(fn () => $configure($generator)->runQueued())->toThrow(RuntimeException::class, $message)
        ->and(SolarisBatchRun::query()->count())->toBe(0);
    Bus::assertNothingBatched();
})->with([
    'closure sanitizer' => [fn (AiGenerator $g) => $g->sanitize(fn (string $v): string => $v)->resultsTo(Create::records()), 'cannot serialise a closure sanitizer'],
    'closure afterWritten' => [fn (AiGenerator $g) => $g->resultsTo(Create::records()->afterWritten(fn () => null)), 'cannot serialise a closure afterWritten hook'],
    'closure afterChunkWritten' => [fn (AiGenerator $g) => $g->resultsTo(Create::records()->afterChunkWritten(fn () => null)), 'cannot serialise a closure afterChunkWritten hook'],
    'closure handler' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(fn () => null)), 'cannot serialise a closure handler'],
    'closure retryWhen' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(RecordingRowHandler::class)->retryWhen(fn () => false)), 'cannot serialise a closure retryWhen'],
]);

it('still rejects a closure completionMessage with a configurator', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued(Queued::make()->completionMessage(fn () => 'done')))
        ->toThrow(RuntimeException::class, 'cannot serialise a closure completionMessage');

    Bus::assertNothingBatched();
});

it('rejects a config that cannot be stored before any run exists', function () {
    Bus::fake();

    $unstorable = new class implements Sanitizer
    {
        public Closure $inner;

        public function __construct()
        {
            $this->inner = fn (string $v): string => $v;
        }

        public function sanitize(string $value): string
        {
            return ($this->inner)($value);
        }
    };

    expect(fn () => AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->sanitize($unstorable)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued())
        ->toThrow(InvalidArgumentException::class, 'a config that cannot be stored');

    expect(SolarisBatchRun::query()->count())->toBe(0);
    Bus::assertNothingBatched();
});

// ── What travels to the worker ───────────────────────────────────

it('carries the configurator only inside the encrypted rebuild config', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->sanitize(fn (string $v): string => $v)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    Bus::assertBatched(function ($batch) use ($run): bool {
        $config = $batch->jobs->first()->config;
        $stored = Crypt::decrypt($config->rebuildConfig);

        return $config->sanitizers === null
            && $config->staging === false
            && $stored instanceof StagedRunConfig
            && $stored->configurator === RecordingStagedRunConfigurator::class
            && $stored->runId === $run->id
            && $stored->run->rebuildConfig === null
            && ! str_contains(serialize($config), RecordingStagedRunConfigurator::class);
    });
});

it('carries no rebuild config without a configurator', function () {
    Bus::fake();

    AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->sanitize(new StripTagsSanitizer)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runQueued();

    Bus::assertBatched(fn ($batch): bool => $batch->jobs->first()->config->rebuildConfig === null
        && $batch->jobs->first()->config->sanitizers !== null);
});

// ── Tampering ────────────────────────────────────────────────────

function configuredRunForTampering(bool $fake = true): SolarisBatchRun
{
    if ($fake) {
        Bus::fake();
    }

    return AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();
}

it('refuses a rebuild config that is not encrypted with the app key', function () {
    $run = configuredRunForTampering();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $job = retamperedJob(['rebuildConfig' => base64_encode(serialize('nope'))]);

    expect(fn () => $job->handle())->toThrow(InvalidArgumentException::class, 'cannot be read');

    expect(SeedCategory::query()->count())->toBe(0)
        ->and(RecordingStagedRunConfigurator::$configuredRuns)->toBe([])
        ->and($run->fresh()->failed)->toBe(1);
    AiGenerator::assertNotCalled();
});

it('refuses a rebuild config stored for another run', function () {
    $run = configuredRunForTampering();
    $other = configuredRunForTampering(fake: false);
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $foreign = retamperedJob([], $other->id)->config->rebuildConfig;
    $job = retamperedJob(['rebuildConfig' => $foreign], $run->id);

    expect($job->config->runId)->toBe($run->id)
        ->and(fn () => $job->handle())->toThrow(InvalidArgumentException::class, 'stored on another run');

    expect(RecordingStagedRunConfigurator::$configuredRuns)->toBe([]);
    AiGenerator::assertNotCalled();
});

it('refuses a rebuild config whose configurator is not a StagedRunConfigurator', function () {
    $run = configuredRunForTampering();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $job = retamperedJob([]);
    $stored = Crypt::decrypt($job->config->rebuildConfig);
    $swapped = new StagedRunConfig(...[...get_object_vars($stored), 'configurator' => RecordingRowHandler::class]);

    $job = retamperedJob(['rebuildConfig' => Crypt::encrypt($swapped)]);

    expect(fn () => $job->handle())->toThrow(InvalidArgumentException::class, 'StagedRunConfigurator');

    expect(SeedCategory::query()->count())->toBe(0)
        ->and($run->fresh()->failed)->toBe(1);
    AiGenerator::assertNotCalled();
});

it('refuses a rebuild config without a configurator', function () {
    configuredRunForTampering();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $job = retamperedJob([]);
    $stored = Crypt::decrypt($job->config->rebuildConfig);
    $stripped = new StagedRunConfig(...[...get_object_vars($stored), 'configurator' => null]);

    $job = retamperedJob(['rebuildConfig' => Crypt::encrypt($stripped)]);

    expect(fn () => $job->handle())->toThrow(InvalidArgumentException::class, 'no configurator');

    AiGenerator::assertNotCalled();
});

// ── An incomplete restore is refused (fix round 1) ───────────────

/**
 * A generator missing one part its configurator must restore: [the original's
 * setup, the configurator's configure(), a fragment of the refusal].
 *
 * @return array<string, array{0: Closure, 1: Closure, 2: string}>
 */
function incompleteRestores(): array
{
    $same = fn (AiGenerator $g): AiGenerator => $g;

    return [
        'forgotten per-field sanitizer' => [fn (AiGenerator $g) => $g->sanitizeField('name', fn (string $v): string => $v)->resultsTo(Create::records()), $same, 'a sanitizer for name'],
        'forgotten default sanitizer' => [fn (AiGenerator $g) => $g->sanitize(fn (string $v): string => $v)->resultsTo(Create::records()), $same, 'the default sanitizer'],
        'forgotten afterWritten hook' => [fn (AiGenerator $g) => $g->resultsTo(Create::records()->afterWritten(fn () => null)), fn (AiGenerator $g) => $g->resultsTo(Create::records()), 'the afterWritten hook'],
        'forgotten afterChunkWritten hook' => [fn (AiGenerator $g) => $g->resultsTo(Create::records()->afterChunkWritten(fn () => null)), fn (AiGenerator $g) => $g->resultsTo(Create::records()), 'the afterChunkWritten hook'],
        'forgotten retryWhen' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(RecordingRowHandler::class)->retryWhen(fn () => false)), fn (AiGenerator $g) => $g->resultsTo(Handle::using(RecordingRowHandler::class)), 'the retryWhen'],
        'forgotten tools' => [fn (AiGenerator $g) => $g->tools([new LookupTool])->resultsTo(Create::records()), $same, 'tools'],
        'tools restored empty' => [fn (AiGenerator $g) => $g->tools([new LookupTool])->resultsTo(Create::records()), fn (AiGenerator $g) => $g->tools([]), 'tools'],
        'destination type changed' => [fn (AiGenerator $g) => $g->resultsTo(Create::records()->afterWritten(fn () => null)), fn (AiGenerator $g) => $g->resultsTo(Handle::using(RecordingRowHandler::class)), 'a different destination'],
        'handler made per chunk' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(fn () => null)), fn (AiGenerator $g) => $g->resultsTo(Handle::bulk(RecordingChunkHandler::class)), 'a different destination'],
    ];
}

function incompleteRestoreGenerator(Closure $original, Closure $configure): AiGenerator
{
    RecordingStagedRunConfigurator::$configure = $configure;

    return $original(AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->reviewUsing(RecordingStagedRunConfigurator::class));
}

it('fails a queued job whose configurator does not restore everything, writing nothing', function (Closure $original, Closure $configure, string $missing) {
    Bus::fake();

    $run = incompleteRestoreGenerator($original, $configure)->runQueued();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    expect(fn () => retamperedJob([])->handle())->toThrow(InvalidArgumentException::class, $missing);

    expect(SeedCategory::query()->count())->toBe(0)
        ->and(RecordingRowHandler::$received)->toBe([])
        ->and($run->fresh()->failed)->toBe(1);
    AiGenerator::assertNotCalled();
})->with(incompleteRestores());

it('refuses to rebuild a staged run whose configurator does not restore everything', function (Closure $original, Closure $configure, string $missing) {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = incompleteRestoreGenerator($original, $configure)->stageInline();

    expect(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class, $missing);
})->with(incompleteRestores());

it('refuses to rebuild a staged run whose configurator does not restore a closure prompt over the rows', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt(fn (array $rows): string => 'Name them.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageInline();

    expect(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class, 'the prompt');

    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $g): AiGenerator => $g->prompt(fn (array $rows): string => 'Name them.');

    expect(AiGenerator::fromStagedRun($run))->toBeInstanceOf(AiGenerator::class);
});

it('does not require a closure prompt over the rows on a queued run (the job carries it)', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt(fn (array $rows): string => 'Name them.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['A'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed);
});

it('passes when the configurator restores every part', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $g): AiGenerator => $g
        ->tools([new LookupTool])
        ->sanitize(fn (string $v): string => strtoupper($v))
        ->sanitizeField('name', fn (string $v): string => $v.'!')
        ->resultsTo(Create::records()->afterWritten(fn () => null)->afterChunkWritten(fn () => null));

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);

    AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->tools([new LookupTool])
        ->sanitize(fn (string $v): string => $v)
        ->sanitizeField('name', fn (string $v): string => $v)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()->afterWritten(fn () => null)->afterChunkWritten(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    expect(SeedCategory::query()->count())->toBe(1);
    assertEveryPromptHasTools();
});

it('keys a failed later chunk of a restored closure Handle run-wide', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(configuredVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::using(fn (RowResult $row) => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    $job = null;
    Bus::assertBatched(function ($batch) use (&$job): bool {
        $job = $batch->jobs->first(fn (ProcessChunkJob $j): bool => $j->chunkOffset === 2);

        return true;
    });

    // The configurator restores nothing: the job fails before its AI call.
    expect(fn () => $job->handle())->toThrow(InvalidArgumentException::class);

    expect(SolarisBatchProblem::query()->where('batch_run_id', $run->id)->pluck('identifier')->all())->toBe(['2']);
});

it('rebuilds the queued generator with the job\'s own user input, not the run meta', function () {
    $seen = [];
    RecordingStagedRunConfigurator::$configure = function (AiGenerator $g) use (&$seen): AiGenerator {
        return $g->resultsTo(Handle::using(function (RowResult $row) use (&$seen): void {
            $seen[] = $row->userInput;
        }));
    };

    Bus::fake();

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(configuredVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']])->userInput(['tone' => 'calm']))
        ->resultsTo(Handle::using(fn (RowResult $row) => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->runQueued();

    $run->update(['meta' => [...$run->meta, 'userInput' => ['tone' => 'tampered']]]);

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);
    retamperedJob([])->handle();

    expect($seen)->toBe([['tone' => 'calm']]);
});
