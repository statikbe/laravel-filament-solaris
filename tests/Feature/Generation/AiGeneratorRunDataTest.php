<?php

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterChunkWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 70: run data is for the app's own code. It reaches handlers, write hooks,
 * completion handlers and the completion message on every path, and never the AI.
 */

class RunDataCompletionMessage implements CompletionMessage
{
    public function message(BatchSummary $summary, array $results): ?string
    {
        return 'Added to list '.($summary->runData['list_id'] ?? 'none');
    }
}

/** Overrides the writer with its 0.6 signature, as an app may. */
class RunDataOwnWriterGenerator extends AiGenerator
{
    protected function buildRecordWriter(string $resultKeyPrefix = '', ?SanitizerExecutor $sanitizers = null): RecordWriter
    {
        return parent::buildRecordWriter($resultKeyPrefix, $sanitizers);
    }
}

beforeEach(function () {
    Sleep::fake();
    RecordingHandler::$received = [];
    RecordingRowHandler::reset();
    RecordingChunkHandler::reset();
    RecordingAfterWritten::reset();
    RecordingAfterChunkWritten::reset();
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

    $laravel = dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations';
    if (! Schema::hasTable('job_batches')) {
        foreach (glob($laravel.'/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
    if (! Schema::hasTable('users')) {
        foreach (glob($laravel.'/*_create_users_table.php') as $file) {
            (include $file)->up();
        }
    }
    if (! Schema::hasTable('agent_conversations')) {
        (require dirname(__DIR__, 3).'/vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);
    config()->set('filament-solaris.batch_tracking.completion.notify', false);
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** @param  array<string, mixed>  $runData */
function runDataGenerator(Create|Handle $destination, array $runData = [], ?Rows $rows = null): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows($rows ?? Rows::from([['name' => 'x']]))
        ->resultsTo($destination)
        ->runData($runData);
}

/** Run on one of the four paths; a staged run is approved by a generator without run data. */
function runWithRunData(Closure $destination, string $method, bool $perRow = false): void
{
    AiGenerator::fake($perRow ? ['name' => 'a'] : ['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);

    $options = fn (Inline|Queued $options): Inline|Queued => $options
        ->onCompletion([RecordingHandler::class])
        ->completionMessage(RunDataCompletionMessage::class);
    $rows = fn (): Rows => $perRow ? Rows::from([['name' => 'x']])->onePerCall() : Rows::from([['name' => 'x']]);
    $generator = runDataGenerator($destination(), ['list_id' => 5, 'tags' => ['a', null]], $rows());

    match ($method) {
        'runInline' => $generator->runInline($options(Inline::make())),
        'runQueued' => $generator->runQueued($options(Queued::make())),
        default => runDataGenerator($destination(), [], $rows())->commit($generator->{$method}()->refresh(), $options(Inline::make())),
    };
}

/** A serialized config as 0.6 stored it: without the run data property. */
function serializedConfigWithoutRunData(BatchRunConfig $config): string
{
    $properties = get_object_vars($config);
    unset($properties['runData']);

    return 'O:'.strlen(BatchRunConfig::class).':"'.BatchRunConfig::class.'"'.substr(serialize($properties), 1);
}

/** Replace the encrypted config of a staged run by an older or unreadable one. */
function replaceRunDataConfig(SolarisBatchRun $run, string $stored): SolarisBatchRun
{
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'config' => $stored]]]);

    return $run->fresh();
}

/** Record what the prompt log and the usage events hold, as text. */
function recordRunDataTraces(): stdClass
{
    config()->set('filament-solaris.prompt_logging.enabled', true);
    $recorded = (object) ['logged' => [], 'events' => []];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($recorded): void {
        $recorded->logged[] = $event->message.json_encode($event->context);
    });
    Event::listen([SolarisResponseReceived::class, SolarisResponseFailed::class], function (object $event) use ($recorded): void {
        $properties = get_object_vars($event);

        // Its message only: a stack trace holds the generator itself.
        if (isset($properties['exception'])) {
            $properties['exception'] = $properties['exception']->getMessage();
        }

        $recorded->events[] = $event::class.print_r($properties, true);
    });

    return $recorded;
}

dataset('run data paths', ['runInline', 'runQueued', 'stageInline', 'stageQueued']);

it('hands run data to the handler, the completion handlers and the message', function (string $method, Closure $destination, bool $perRow) {
    runWithRunData($destination, $method, $perRow);

    $rows = [...RecordingRowHandler::$received, ...array_merge(...RecordingChunkHandler::$received)];
    $expected = ['list_id' => 5, 'tags' => ['a', null]];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->runData)->toBe($expected)
        ->and(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->runData)->toBe($expected)
        ->and(RecordingHandler::$received[0]->message)->toBe('Added to list 5');
})->with('run data paths')->with([
    'per row' => [fn (): Handle => Handle::using(RecordingRowHandler::class), false],
    'per chunk' => [fn (): Handle => Handle::bulk(RecordingChunkHandler::class), false],
    'one call per row' => [fn (): Handle => Handle::using(RecordingRowHandler::class), true],
]);

it('hands run data to the write hooks', function (string $method) {
    runWithRunData(fn (): Create => Create::records()
        ->afterWritten(RecordingAfterWritten::class)
        ->afterChunkWritten(RecordingAfterChunkWritten::class), $method);

    $expected = ['list_id' => 5, 'tags' => ['a', null]];

    expect(RecordingAfterWritten::$received)->toHaveCount(1)
        ->and(RecordingAfterWritten::$received[0]->runData)->toBe($expected)
        ->and(RecordingAfterChunkWritten::$received[0][0]->runData)->toBe($expected)
        ->and(RecordingHandler::$received[0]->runData)->toBe($expected);
})->with('run data paths');

it('hands run data to a run without source rows', function (string $method) {
    AiGenerator::fake(['records' => [['name' => 'a']], 'failed' => []]);

    runDataGenerator(Handle::using(RecordingRowHandler::class), ['list_id' => 5], Rows::extract())
        ->{$method}(($method === 'runInline' ? Inline::make() : Queued::make())->onCompletion([RecordingHandler::class]));

    expect(RecordingRowHandler::$received[0]->runData)->toBe(['list_id' => 5])
        ->and(RecordingHandler::$received[0]->runData)->toBe(['list_id' => 5]);
})->with(['runInline', 'runQueued']);

it('keeps run data away from the AI', function () {
    $marker = 'private-marker-7f3a';
    $user = NotifiableUser::query()->firstOrCreate(['email' => 'r@example.test'], ['name' => 'R', 'password' => 'x']);
    $this->actingAs($user);
    $recorded = recordRunDataTraces();
    $promptArguments = $prompts = [];

    AiGenerator::fakeEach([
        ['records' => [['name' => 'a']], 'failed' => []],
        ['records' => [['_row' => 1, 'name' => 'A']], 'failed' => []],
    ]);

    $generator = AiGenerator::make()
        ->prompt(function (mixed ...$arguments) use (&$promptArguments): string {
            $promptArguments[] = $arguments;

            return 'Read.';
        })
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::extract()->userInput(['lang' => 'nl']))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runData(['secret' => $marker]);

    $run = $generator->stageInline();
    $html = Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->html();
    $run->stagedRecords()->sole()->update(['draft_comment' => 'Capitals, please.']);
    $generator->refine($run);

    AiGenerator::assertPrompted(function (AgentPrompt $prompt) use (&$prompts): bool {
        $prompts[] = $prompt->prompt.$prompt->agent->instructions();

        return count($prompts) === 2;
    });

    expect($run->meta['runData'])->toBe(['secret' => $marker])
        ->and(implode($prompts))->not->toContain($marker)
        ->and($recorded->logged)->not->toBeEmpty()
        ->and(implode($recorded->logged))->not->toContain($marker)
        ->and($recorded->events)->toHaveCount(2)
        ->and(implode($recorded->events))->not->toContain($marker)
        ->and($html)->toContain('wire:id')->not->toContain($marker)
        ->and($promptArguments)->not->toBeEmpty()->each->toBe([['lang' => 'nl']]);
});

it('keeps run data away from the AI inline and queued, also when the call fails', function (string $method, bool $perRow, bool $fails) {
    $marker = 'private-marker-7f3a';
    $recorded = recordRunDataTraces();
    $prompts = [];

    $fails
        ? AiGenerator::fakeError('provider down')
        : AiGenerator::fake($perRow ? ['name' => 'a'] : ['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);

    $rows = Rows::from([['name' => 'x']]);
    runDataGenerator(Handle::using(RecordingRowHandler::class), ['secret' => $marker], $perRow ? $rows->onePerCall() : $rows)->{$method}();

    AiGenerator::assertPrompted(function (AgentPrompt $prompt) use (&$prompts): bool {
        $prompts[] = $prompt->prompt.$prompt->agent->instructions();

        return true;
    });

    expect(implode($prompts))->toContain('Name it.')->not->toContain($marker)
        ->and(implode($recorded->logged))->not->toContain($marker)
        ->and($recorded->events)->toHaveCount(1)
        ->and($recorded->events[0])->toStartWith($fails ? SolarisResponseFailed::class : SolarisResponseReceived::class)
        ->not->toContain($marker);
})->with(['runInline', 'runQueued'])
    ->with(['batched' => false, 'one call per row' => true])
    ->with(['answered' => false, 'failed' => true]);

it('approves with the run data of the start', function (string $method) {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);
    $destination = fn (): Handle => Handle::using(RecordingRowHandler::class);

    $run = runDataGenerator($destination(), ['list_id' => 1])->{$method}()->refresh();
    runDataGenerator($destination(), ['list_id' => 2])->commit($run, Inline::make()->onCompletion([RecordingHandler::class]));

    expect(RecordingRowHandler::$received[0]->runData)->toBe(['list_id' => 1])
        ->and(RecordingHandler::$received[0]->runData)->toBe(['list_id' => 1]);
})->with(['stageInline', 'stageQueued']);

it('approves with the run data in meta when the stored config cannot be read', function (array $started) {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);
    $destination = fn (): Handle => Handle::using(RecordingRowHandler::class);

    $run = replaceRunDataConfig(runDataGenerator($destination(), $started)->stageInline(), 'unreadable');
    $summary = runDataGenerator($destination(), ['list_id' => 2])->commit($run);

    expect(RecordingRowHandler::$received[0]->runData)->toBe($started)
        ->and($summary->runData)->toBe($started);
})->with([
    'started with run data' => [['list_id' => 1]],
    'started without' => [[]],
]);

it('keeps the stored run data when a configurator returns another generator', function (string $method) {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);
    RecordingStagedRunConfigurator::$configure = fn (): AiGenerator => runDataGenerator(Handle::using(RecordingRowHandler::class), ['list_id' => 2]);
    RecordingStagedRunConfigurator::$canReviewUsing = fn (): bool => true;

    $run = runDataGenerator(Handle::using(RecordingRowHandler::class), ['list_id' => 1])
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->{$method}();

    if ($method === 'stageQueued') {
        AiGenerator::fromStagedRun($run->refresh())->commit($run);
    }

    expect(RecordingRowHandler::$received[0]->runData)->toBe(['list_id' => 1]);
})->with(['runQueued', 'stageQueued']);

it('refuses a closure, model or object', function (Closure $value, string $message) {
    expect(fn () => runDataGenerator(Create::records(), ['list' => $value()])->runQueued())
        ->toThrow(InvalidArgumentException::class, $message)
        ->and(SolarisBatchRun::count())->toBe(0);
})->with([
    'closure' => [fn (): Closure => fn () => 1, 'AiGenerator: ->runData() takes plain values only; list is a Closure.'],
    'model' => [fn (): SeedCategory => new SeedCategory, 'Pass its key.'],
    'object' => [fn (): stdClass => new stdClass, 'list is a stdClass.'],
]);

it('refuses run data on a single call', function () {
    AiGenerator::fake(['name' => 'a']);
    $generator = fn (array $runData): AiGenerator => AiGenerator::make()
        ->prompt('Name it.')->forModel(SeedCategory::class)->only(['name'])->runData($runData);

    expect(fn () => $generator(['list_id' => 5])->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->runData() needs ->resultsTo(); a single call hands its result back to you.');
    AiGenerator::assertNotCalled();

    expect($generator([])->runInline()->data)->toBe(['name' => 'a']);
});

it('hands run data to the hooks of a generator with its own record writer', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);

    RunDataOwnWriterGenerator::make()
        ->prompt('Name it.')->forModel(SeedCategory::class)->only(['name'])
        ->inputRows(Rows::from([['name' => 'x']]))
        ->resultsTo(Create::records()->afterWritten(RecordingAfterWritten::class))
        ->runData(['list_id' => 5])
        ->runInline();

    expect(RecordingAfterWritten::$received[0]->runData)->toBe(['list_id' => 5]);
});

it('stores a run without run data as before', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);

    $summary = runDataGenerator(Create::records())->runInline(Inline::make()->track());

    expect($summary->run()->meta)->not->toHaveKey('runData')
        ->and($summary->runData)->toBe([]);
});

// ── Stored by 0.6 ────────────────────────────────────────────────

it('reads a config and a job stored without run data', function () {
    $config = makeRunConfig('run-1');
    $old = serializedConfigWithoutRunData($config);
    $job = str_replace(serialize($config), $old, serialize(new ProcessChunkJob($config, 'Name it.', [])));

    expect($job)->not->toContain('runData')
        ->and(unserialize($old)->runData)->toBe([])
        ->and(unserialize($job)->config->runData)->toBe([]);
});

it('reads a row and a summary an app queued without run data', function (object $value) {
    $properties = get_object_vars($value);
    unset($properties['runData']);
    $class = $value::class;

    expect(unserialize('O:'.strlen($class).':"'.$class.'"'.substr(serialize($properties), 1)))->toEqual($value);
})->with([
    'row' => fn () => new RowResult(['name' => 'a'], null, [], 0, 'k:0', null, []),
    'summary' => fn () => new BatchSummary('import', null, 1, 0, 0, BatchRunStatus::Completed, true),
]);

it('approves a review stored without run data', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a']], 'failed' => []]);
    $destination = fn (): Handle => Handle::using(RecordingRowHandler::class);
    $run = runDataGenerator($destination())->stageInline();

    /** @var StagedRunConfig $config */
    $config = Crypt::decrypt($run->meta['review']['config']);
    $old = str_replace(serialize($config->run), serializedConfigWithoutRunData($config->run), serialize($config));
    expect($old)->not->toContain('runData');

    runDataGenerator($destination(), ['list_id' => 2])->commit(replaceRunDataConfig($run, Crypt::encryptString($old)));

    expect(RecordingRowHandler::$received[0]->runData)->toBe([]);
});
