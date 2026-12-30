<?php

use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GeneratedRows;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Support\Batch\RecordsSchemaBuilder;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 68: Rows::extract() reads an unknown number of records from the input,
 * and a run without source rows tells "nothing found" from an unusable answer.
 */

beforeEach(function () {
    Sleep::fake();
    RecordingHandler::$received = [];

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
    if (! Schema::hasTable('notifications')) {
        foreach (glob($laravel.'/notifications/*_create_notifications_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);
    config()->set('filament-solaris.batch_tracking.completion.notify', true);
});

afterEach(function () {
    AiGeneratorFake::reset();
    AiGenerateActionFake::reset();
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function extractUser(): NotifiableUser
{
    return NotifiableUser::query()->firstOrCreate(['email' => 'x@example.test'], ['name' => 'X', 'password' => 'x']);
}

function extractor(?Rows $rows = null): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Read every word.')
        ->forUser(extractUser())
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows($rows ?? Rows::extract()->userInput(['lang' => 'nl']))
        ->resultsTo(Create::records());
}

/** Run on one of the four paths; returns the tracked run. */
function runExtraction(AiGenerator $generator, string $method): SolarisBatchRun
{
    $result = match ($method) {
        'runInline' => $generator->runInline(Inline::make()->track()->onCompletion([RecordingHandler::class]))->run(),
        'runQueued' => $generator->runQueued(Queued::make()->onCompletion([NotifyOnBatchCompletion::class])),
        default => $generator->{$method}(),
    };

    return $result->refresh();
}

/** @return array<int, string> */
function extractNotifications(): array
{
    return DB::table('notifications')->pluck('data')->map(fn (string $data): string => json_decode($data, true)['title'])->all();
}

dataset('paths', ['runInline', 'runQueued', 'stageInline', 'stageQueued']);

it('asks for every record instead of a number, on every path', function (string $method) {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'a'], ['_index' => 1, 'name' => 'b']], 'failed' => []]);

    $run = runExtraction(extractor(), $method);

    expect(str_starts_with($method, 'stage') ? $run->stagedRecords()->count() : SeedCategory::count())->toBe(2);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === <<<'TXT'
        Read every word.

        ## User context
        ```json
        {
            "lang": "nl"
        }
        ```

        ## Instructions
        Return one entry in `records` for every record found in the input, in the order they appear.
        Do not add records that are not in the input. Return an empty `records` array when there are none.
        For any input you cannot process (e.g., malformed line, ambiguous source data), add an entry to `failed` with an `identifier` describing the failed input (line number, source excerpt) and a short `reason`.
        TXT);
})->with('paths');

it('keeps the prompt of generate()', function () {
    AiGenerator::fake(['records' => [['name' => 'a']], 'failed' => []]);

    extractor(Rows::generate(3))->runInline();

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_starts_with(
        $prompt->prompt,
        "Read every word.\n\nGenerate 3 records.\n\n## Instructions\nReturn generated records in the `records` array.\nFor any input",
    ));
});

it('describes _index and requires records by the kind of run', function () {
    $schema = fn (bool ...$options): array => array_map(
        fn ($type): array => $type->toArray(),
        (new RecordsSchemaBuilder)->buildFromProperties($s = new JsonSchemaTypeFactory, ['name' => $s->string()], '_index', ...$options),
    );
    $index = fn (array $schema): string => $schema['records']['items']['properties']['_index']['description'];

    expect($index($schema(sourced: false, extracted: true)))->toBe('Position of this record in `records`, starting at 0.')
        ->and($index($schema(sourced: false)))->toBe($index($schema()));

    $required = function (bool $sourced): array {
        $factory = new JsonSchemaTypeFactory;

        return $factory->object((new RecordsSchemaBuilder)->buildFromProperties($factory, ['name' => $factory->string()], '_index', sourced: $sourced))->toArray()['required'] ?? [];
    };

    expect($required(false))->toBe(['records'])->and($required(true))->toBe([]);
});

it('refuses Update::records()', function () {
    AiGenerator::make()->prompt('x')->forModel(SeedCategory::class)
        ->inputRows(Rows::extract())->resultsTo(Update::records())->runInline();
})->throws(InvalidArgumentException::class, 'needs ->inputRows(Rows::from(...))');

it('stores the extract mode, rebuilds it, refines in one call and approves', function () {
    AiGenerator::fakeEach([
        ['records' => [['name' => 'a'], ['name' => 'b']], 'failed' => []],
        ['records' => [['_row' => 1, 'name' => 'A']], 'failed' => []],
    ]);
    if (! Schema::hasTable('agent_conversations')) {
        (require dirname(__DIR__, 3).'/vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    $run = runExtraction(extractor(), 'stageInline');

    $config = Crypt::decrypt($run->meta['review']['config']);
    expect($config->rowsMode)->toBe(StagedRunConfig::ROWS_EXTRACT)
        ->and($config->run->extract)->toBeTrue()
        ->and(AiGenerator::stagedRefineCalls($run, 25))->toBe(1);

    $first = $run->stagedRecords()->orderBy('position')->first();
    expect($first->id)->toBe(1);
    $first->update(['draft_comment' => 'Capitals']);

    AiGenerator::fromStagedRun($run)->forUser(extractUser())->refine($run, null);
    AiGenerator::fromStagedRun($run->refresh())->forUser(extractUser())->commit($run);

    expect(SeedCategory::orderBy('id')->pluck('name')->all())->toBe(['A', 'b'])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed);
});

it('still rebuilds a run stored with the scratch mode', function () {
    AiGenerator::fake(['records' => [['name' => 'a']], 'failed' => []]);
    $run = runExtraction(extractor(Rows::generate(4)), 'stageInline');

    expect(Crypt::decrypt($run->meta['review']['config'])->rowsMode)->toBe(StagedRunConfig::ROWS_SCRATCH);

    $rows = (new ReflectionProperty(AiGenerator::class, 'inputRows'))->getValue(AiGenerator::fromStagedRun($run));
    expect($rows)->toBeInstanceOf(GeneratedRows::class)->and($rows->getCount())->toBe(4);
});

// ── Nothing found, or no usable answer ───────────────────────────

it('completes a run whose answer holds no records', function (string $method, Closure $rows) {
    Event::fake([SolarisBatchCompleted::class]);
    AiGenerator::fake(['records' => [], 'failed' => []]);

    $run = runExtraction(extractor($rows()), $method);

    expect($run->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded + $run->failed)->toBe(0)
        ->and($run->finished_at)->not->toBeNull();
    Event::assertDispatchedTimes(SolarisBatchCompleted::class, 1);

    if ($method === 'runInline') {
        expect(RecordingHandler::$received[0]->nothingFound)->toBeTrue();
    } elseif ($method !== 'stageInline') { // headless and inline: the caller tells the user
        expect(extractNotifications())->toBe(['No records were found.']);
    }
})->with('paths')->with([
    'extract' => [fn (): Rows => Rows::extract()],
    'generate' => [fn (): Rows => Rows::generate(2)],
]);

it('still opens a review when the AI only reported failures', function (string $method) {
    AiGenerator::fake(['records' => [], 'failed' => [['identifier' => 'photo', 'reason' => 'too blurry']]]);

    $run = runExtraction(extractor(), $method);

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->sole()->reason)->toBe('too blurry');
})->with(['stageInline', 'stageQueued']);

it('fails an answer without records', function (string $method) {
    AiGenerator::fake(['failed' => []]);
    $message = 'AI response error: the answer has no records';

    if (in_array($method, ['runInline', 'stageInline'], true)) {
        expect(fn () => runExtraction(extractor(), $method))->toThrow(BatchGenerationException::class, $message);

        if ($method === 'stageInline') {
            expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Failed);
        }
    } else {
        $run = runExtraction(extractor(), $method);

        expect($run->failed)->toBe(1)
            ->and($run->problems()->sole()->reason)->toBe($message)
            ->and(extractNotifications())->not->toContain('No records were found.');
    }

    expect(SeedCategory::count())->toBe(0);
})->with('paths');

it('still reads a missing records as empty on a run with source rows', function () {
    AiGenerator::fake(['failed' => []]);

    $summary = extractor(Rows::from([['name' => 'a']]))->runInline();
    expect($summary->failed)->toBe(1)->and($summary->nothingFound)->toBeFalse();
});

it('finishes a run with an empty source without an AI call', function (string $method, Closure $source) {
    Event::fake([SolarisBatchCompleted::class]);
    AiGenerator::fake(['records' => [], 'failed' => []]);

    $run = runExtraction(extractor($source()), $method);

    expect($run->status)->toBe(BatchRunStatus::Completed)
        ->and($run->total)->toBe(0)
        ->and($run->finished_at)->not->toBeNull();
    Event::assertDispatchedTimes(SolarisBatchCompleted::class, 1);
    AiGenerator::assertNotCalled();

    if ($method !== 'stageInline') {
        expect(extractNotifications())->toBe([$method === 'runQueued' ? 'Processed 0 records.' : 'No records were found.']);
    }
})->with(['runQueued', 'stageInline', 'stageQueued'])->with([
    'array' => [fn (): Rows => Rows::from([])],
    'generator' => [fn (): Rows => Rows::from((fn () => yield from [])())],
    'one per call' => [fn (): Rows => Rows::from([])->onePerCall()],
]);

// ── AiGenerateAction ─────────────────────────────────────────────

it('extracts through the action', function (bool $queued) {
    AiGenerateAction::fake(['records' => [['name' => 'a'], ['name' => 'b']], 'failed' => []]);

    AiGenerateAction::make('import')->forModel(SeedCategory::class)->only(['name'])
        ->prompt('Read.')->extract()->queued($queued)->createRecords()->execute();

    expect(SeedCategory::count())->toBe(2);
    AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, 'Generate')
        && str_contains($prompt->prompt, 'for every record found in the input'));
})->with(['inline' => false, 'queued' => true]);

it('uses ->count() when a closure turns extract off', function () {
    AiGenerateAction::fake(['records' => [['name' => 'a']], 'failed' => []]);

    AiGenerateAction::make('import')->forModel(SeedCategory::class)->only(['name'])->prompt('Read.')
        ->count(3)->extract(fn (array $userInput): bool => $userInput['read'])->createRecords()->execute(['read' => false]);

    AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Generate 3 records.'));
});

it('rejects extract() with setters that define the rows', function (Closure $configure, string $message) {
    $action = $configure(AiGenerateAction::make('import')->prompt('Read.')->extract());

    expect(fn () => $action->execute())->toThrow(RuntimeException::class, $message);
})->with([
    'count' => [fn ($a) => $a->forModel(SeedCategory::class)->createRecords()->count(1), '->extract() and ->count()'],
    'sourceRecords' => [fn ($a) => $a->forModel(SeedCategory::class)->createRecords()->sourceRecords([['name' => 'a']]), 'incompatible with ->sourceRecords()'],
    'outputSchema' => [fn ($a) => $a->outputSchema(fn ($s) => ['a' => $s->string()])->handleUsing(fn () => null), 'needs ->forModel()'],
]);

it('opens no review when nothing was found', function () {
    $this->actingAs(extractUser());
    AiGenerateAction::fake(['records' => [], 'failed' => []]);

    Livewire::test(ReviewGenerateComponent::class)
        ->callAction('reviewSeed')
        ->assertNotified('No records were found.')
        ->assertSet('mountedActions', []);

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Completed);
});

// ── Uploads ──────────────────────────────────────────────────────

it('accepts uploads as attachments, run-level and per row, inline and queued', function (string $method, bool $perRow) {
    $path = tempnam(sys_get_temp_dir(), 'solaris');
    file_put_contents($path, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9");
    $upload = new UploadedFile($path, 'photo.jpg', 'application/octet-stream', test: true);

    AiGenerator::fake($perRow ? ['name' => 'a'] : ['records' => [['name' => 'a']], 'failed' => []]);

    $generator = $perRow
        ? extractor(Rows::from([['name' => 'x']])->onePerCall()->attachments(fn (): UploadedFile => $upload))
        : extractor()->attachments([$upload]);
    $generator->{$method}();
    unlink($path);

    AiGenerator::assertCalledWithAttachments(fn (array $files): bool => count($files) === 1
        && $files[0]->toArray()['type'] === 'base64-image'
        && $files[0]->toArray()['mime'] === 'image/jpeg');
})->with(['runInline', 'runQueued'])->with(['run-level' => false, 'per row' => true]);
