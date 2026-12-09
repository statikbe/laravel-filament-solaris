<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Support\Metadata\ClosureFieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\ConfidenceMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
    RecordingRowHandler::reset();
    RecordingStagedRunConfigurator::reset();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });

    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function metadataGenerator(): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name', 'slug']);
}

/**
 * An evidence envelope.
 *
 * @return array{value: mixed, evidence: string}
 */
function ev(mixed $value, string $evidence = 'verbatim'): array
{
    return ['value' => $value, 'evidence' => $evidence];
}

/**
 * The schema of the (last) AI call, as plain arrays.
 *
 * @return array<string, mixed>
 */
function sentSchema(): array
{
    $schema = null;

    AiGenerator::assertPrompted(function (AgentPrompt $prompt) use (&$schema): bool {
        $schema = array_map(fn ($type) => $type->toArray(), $prompt->agent->schema(new JsonSchemaTypeFactory));

        return true;
    });

    return $schema;
}

// ── Schema and prompt ───────────────────────────────────────────

it('wraps every field of a batched call inside records[].items, never the identifier', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ev('A'), 'slug' => ev('a')]], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata(EvidenceMetadata::make())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runInline();

    $properties = sentSchema()['records']['items']['properties'];

    expect(array_keys($properties))->toBe(['name', 'slug', '_index'])
        ->and(array_keys($properties['name']['properties']))->toBe(['value', 'evidence'])
        ->and(array_keys($properties['slug']['properties']))->toBe(['value', 'evidence'])
        ->and($properties['_index']['type'])->toBe('integer');
});

it('wraps the row schema of a one-call-per-row run', function () {
    AiGenerator::fake(['name' => ev('A'), 'slug' => ev('a')]);

    metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runInline();

    $schema = sentSchema();

    expect(array_keys($schema))->toBe(['name', 'slug'])
        ->and(array_keys($schema['name']['properties']))->toBe(['value', 'evidence']);
});

it('wraps the records of a from-scratch run', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ev('A'), 'slug' => ev('a')]], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::generate(1))
        ->resultsTo(Create::records())
        ->runInline();

    $properties = sentSchema()['records']['items']['properties'];

    expect(array_keys($properties['name']['properties']))->toBe(['value', 'evidence'])
        ->and($properties['_index']['type'])->toBe('integer')
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['A']);
});

it('adds the metadata prompt fragment with the instructions', function () {
    AiGenerator::fake(['records' => [], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata()
        ->fieldMetadataInstructions(fn (array $userInput): string => 'Be strict about '.$userInput['topic'].'.')
        ->inputRows(Rows::from([['name' => 'a']])->userInput(['topic' => 'names']))
        ->resultsTo(Create::records())
        ->runInline();

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, filament_solaris_trans('metadata.prompt'))
        && str_contains($prompt->prompt, 'Be strict about names.')
        && ! str_contains($prompt->prompt, 'evidence: one of'));
});

it('uses the preset\'s own instructions without fieldMetadataInstructions()', function () {
    AiGenerator::fake(['records' => [], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runInline();

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'evidence: one of'));
});

it('asks for no metadata when fieldMetadata() is not called, or set to null', function (Closure $configure) {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $configure(metadataGenerator())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runInline();

    expect(sentSchema()['records']['items']['properties']['name']['type'])->toBe('string')
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['A']);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, filament_solaris_trans('metadata.prompt')));
})->with([
    'not called' => [fn (AiGenerator $g): AiGenerator => $g],
    'null' => [fn (AiGenerator $g): AiGenerator => $g->fieldMetadata()->fieldMetadata(null)],
]);

it('defaults to evidence metadata without an argument', function () {
    expect(AiGenerator::make()->fieldMetadata()->getFieldMetadata())->toBeInstanceOf(EvidenceMetadata::class)
        ->and(AiGenerator::make()->getFieldMetadata())->toBeNull()
        ->and(AiGenerator::make()->fieldMetadata(ConfidenceMetadata::make())->getFieldMetadata())->toBeInstanceOf(ConfidenceMetadata::class);
});

it('takes a closure returning the keys', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ['value' => 'A', 'source' => 'line 1'], 'slug' => ['value' => null, 'source' => 'none']]], 'failed' => []]);

    $written = [];

    $generator = metadataGenerator()
        ->fieldMetadata(fn (JsonSchemaTypeFactory $s): array => ['source' => $s->string()->required()])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()->afterWritten(function (WrittenRecord $record) use (&$written): void {
            $written[] = $record->metadata;
        }));

    expect($generator->getFieldMetadata())->toBeInstanceOf(ClosureFieldMetadata::class);

    $generator->runInline();

    expect(array_keys(sentSchema()['records']['items']['properties']['name']['properties']))->toBe(['value', 'source'])
        ->and($written)->toBe([['name' => ['source' => 'line 1'], 'slug' => ['source' => 'none']]]);
});

// ── Unwrapping ──────────────────────────────────────────────────

it('writes plain, sanitized values and hands the metadata to afterWritten', function () {
    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => ev('<b>A</b>'), 'slug' => ev('a', 'derived')],
        ['_index' => 1, 'name' => ev('B', 'derived'), 'slug' => ev(null)],
    ], 'failed' => []]);

    $written = [];

    $summary = metadataGenerator()
        ->fieldMetadata()
        ->sanitize(new StripTagsSanitizer)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records()->afterWritten(function (WrittenRecord $record) use (&$written): void {
            $written[$record->model->name] = $record->metadata;
        }))
        ->runInline(Inline::make());

    expect($summary->succeeded)->toBe(2)
        ->and(SeedCategory::query()->orderBy('id')->get(['name', 'slug'])->toArray())->toBe([
            ['name' => 'A', 'slug' => 'a'],
            ['name' => 'B', 'slug' => null],
        ])
        ->and($written)->toBe([
            'A' => ['name' => ['evidence' => 'verbatim'], 'slug' => ['evidence' => 'derived']],
            'B' => ['name' => ['evidence' => 'derived'], 'slug' => ['evidence' => 'verbatim']],
        ]);
});

it('hands a handler the plain output and the metadata on RowResult', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => ev('ok', 'derived')]], 'failed' => []]);

    $received = [];

    AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->runInline();

    expect($received)->toHaveCount(1)
        ->and($received[0]->output)->toBe(['verdict' => 'ok'])
        ->and($received[0]->metadata)->toBe(['verdict' => ['evidence' => 'derived']]);
});

it('leaves RowResult metadata empty without field metadata', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $received = [];

    AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->runInline();

    expect($received[0]->metadata)->toBe([]);
});

it('unwraps an update run keyed on the primary key', function () {
    $a = SeedCategory::create(['name' => 'a']);

    AiGenerator::fake(['records' => [['id' => $a->id, 'name' => ev('A'), 'slug' => ev('a')]], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from(SeedCategory::query()->get()))
        ->resultsTo(Update::records())
        ->runInline();

    expect($a->fresh()->only(['name', 'slug']))->toBe(['name' => 'A', 'slug' => 'a']);
});

it('fails a row whose required field comes back without a value', function (mixed $envelope) {
    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => $envelope, 'slug' => ev('a')],
        ['_index' => 1, 'name' => ev('B'), 'slug' => null],
    ], 'failed' => []]);

    $summary = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and(SeedCategory::query()->get(['name', 'slug'])->toArray())->toBe([['name' => 'B', 'slug' => null]])
        ->and(SolarisBatchProblem::query()->pluck('reason')->all())->toBe(['incomplete answer: missing name']);
})->with([
    'a null envelope' => [null],
    'no value key' => [['evidence' => 'derived']],
    'a plain value' => ['A'],
    'a null value' => [ev(null, 'derived')],
]);

it('fails a one-call-per-row row whose required field has no value', function () {
    AiGenerator::fakeEach([
        ['name' => null, 'slug' => ev('a')],
        ['name' => ev('B'), 'slug' => ev('b')],
    ]);

    $summary = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall())
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(1)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['B'])
        ->and(SolarisBatchProblem::query()->pluck('reason')->all())->toBe(['incomplete answer: missing name']);
});

it('fails a from-scratch record whose required field has no value', function () {
    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => null, 'slug' => ev('a')],
        ['_index' => 1, 'name' => ev('B'), 'slug' => ev('b')],
    ], 'failed' => []]);

    $summary = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['B']);
});

// ── Staging and refine ──────────────────────────────────────────

it('stages plain values with the wrapped schema', function () {
    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => ev('A'), 'slug' => ev('a')],
        ['_index' => 1, 'name' => null, 'slug' => ev('b')],
    ], 'failed' => []]);

    $run = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->stageInline();

    $rows = $run->stagedRecords()->orderBy('position')->get();

    expect(array_keys(sentSchema()['records']['items']['properties']['name']['properties']))->toBe(['value', 'evidence'])
        ->and($rows[0]->proposed)->toBe(['name' => 'A', 'slug' => 'a'])
        ->and($rows[0]->status)->toBe(StagedRecordStatus::Ready)
        ->and($rows[1]->status)->toBe(StagedRecordStatus::Failed)
        ->and($rows[1]->reason)->toBe('incomplete answer: missing name');
});

it('refines with the wrapped schema and stores plain values', function () {
    $run = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records());

    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => ev('A'), 'slug' => ev('a')],
        ['_index' => 1, 'name' => ev('B'), 'slug' => ev('b')],
    ], 'failed' => []]);

    $staged = $run->stageInline();
    $rows = $staged->stagedRecords()->orderBy('position')->get();
    $rows[0]->update(['draft_comment' => 'Longer']);
    $rows[1]->update(['draft_comment' => 'Drop it']);

    AiGeneratorFake::reset();
    AiGenerator::fake(['records' => [
        ['_row' => $rows[0]->id, 'name' => ev('Alpha', 'derived'), 'slug' => ev('alpha', 'derived')],
        ['_row' => $rows[1]->id, 'name' => null, 'slug' => ev('b')],
    ], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([])->perCall(10))
        ->resultsTo(Create::records())
        ->refine($staged, 'm');

    $properties = sentSchema()['records']['items']['properties'];

    expect(array_keys($properties['name']['properties']))->toBe(['value', 'evidence'])
        ->and($properties['_row']['type'])->toBe('integer')
        ->and($rows[0]->fresh()->proposed)->toBe(['name' => 'Alpha', 'slug' => 'alpha'])
        ->and($rows[1]->fresh()->status)->toBe(StagedRecordStatus::Failed)
        ->and($rows[1]->fresh()->reason)->toBe('incomplete answer: missing name')
        ->and($rows[1]->fresh()->proposed)->toBe(['name' => 'B', 'slug' => 'b']);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->agent->instructions(), filament_solaris_trans('metadata.prompt')));
});

// ── Queue ───────────────────────────────────────────────────────

it('carries a class metadata to the worker of a queued run', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ev('A'), 'slug' => ev('a', 'derived')]], 'failed' => []]);

    $run = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(array_keys(sentSchema()['records']['items']['properties']['name']['properties']))->toBe(['value', 'evidence'])
        ->and(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['name' => 'A', 'slug' => 'a'])
        ->and(RecordingRowHandler::$received[0]->metadata)->toBe(['name' => ['evidence' => 'verbatim'], 'slug' => ['evidence' => 'derived']]);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, filament_solaris_trans('metadata.prompt')));
});

it('fails a queued row whose required field has no value', function () {
    AiGenerator::fake(['name' => null, 'slug' => ev('a')]);

    $run = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->runQueued();

    expect(SeedCategory::query()->count())->toBe(0)
        ->and(SolarisBatchProblem::query()->where('batch_run_id', $run->id)->pluck('reason')->all())->toBe(['incomplete answer: missing name']);
});

it('rejects a closure metadata on the queue', function () {
    $generator = metadataGenerator()
        ->fieldMetadata(fn (JsonSchemaTypeFactory $s): array => ['source' => $s->string()])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records());

    expect(fn () => $generator->runQueued())->toThrow(RuntimeException::class, 'closure fieldMetadata')
        ->and(fn () => $generator->stageQueued())->toThrow(InvalidArgumentException::class, 'a closure fieldMetadata')
        ->and(SolarisBatchRun::query()->count())->toBe(0);
});

it('accepts a closure metadata on the queue when a configurator restores it', function () {
    $keys = fn (JsonSchemaTypeFactory $s): array => ['source' => $s->string()->required()];
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $g): AiGenerator => $g->fieldMetadata($keys);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ['value' => 'A', 'source' => 'row'], 'slug' => null]], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata($keys)
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    expect(RecordingRowHandler::$received[0]->output)->toBe(['name' => 'A', 'slug' => null])
        ->and(RecordingRowHandler::$received[0]->metadata)->toBe(['name' => ['source' => 'row']]);
});

it('refuses a rebuild whose configurator does not restore the closure metadata', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $g): AiGenerator => $g;

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ['value' => 'A', 'source' => 'row'], 'slug' => null]], 'failed' => []]);

    $run = metadataGenerator()
        ->fieldMetadata(fn (JsonSchemaTypeFactory $s): array => ['source' => $s->string()->required()])
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();

    expect(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class, 'did not restore the fieldMetadata');
});

it('stages on the queue with a class metadata and rebuilds it from the run', function () {
    EchoGeneratorFake::using(fn (array $rows): array => [
        'records' => array_map(fn (array $row): array => ['_index' => $row['_index'], 'name' => ev(strtoupper($row['name'])), 'slug' => ev(null, 'derived')], $rows),
        'failed' => [],
    ]);

    $run = metadataGenerator()
        ->fieldMetadata(ConfidenceMetadata::make())
        ->fieldMetadataInstructions('Rate honestly.')
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    // EchoGeneratorFake answers with evidence envelopes; confidence keys are ignored by unwrap anyway.
    $rebuilt = AiGenerator::fromStagedRun($run->fresh());

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->orderBy('position')->pluck('proposed')->all())->toBe([
            ['name' => 'A', 'slug' => null],
            ['name' => 'B', 'slug' => null],
        ])
        ->and($rebuilt->getFieldMetadata())->toBeInstanceOf(ConfidenceMetadata::class)
        ->and($rebuilt->getFieldMetadataInstructions())->toBe('Rate honestly.');
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Rate honestly.'));
});

it('commits a staged run with metadata as plain values', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ev('A'), 'slug' => ev('a')]], 'failed' => []]);

    $generator = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records());

    $run = $generator->stageInline();
    $generator->commit($run);

    expect(SeedCategory::query()->get(['name', 'slug'])->toArray())->toBe([['name' => 'A', 'slug' => 'a']])
        ->and(SolarisStagedRecord::query()->count())->toBe(0);
});

// ── Staged metadata (part B) ────────────────────────────────────

it('stores each staged row\'s metadata; failed rows have none', function () {
    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => ev('A'), 'slug' => ev('a', 'derived')],
        ['_index' => 1, 'name' => null, 'slug' => ev('b')],
    ], 'failed' => []]);

    $run = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->stageInline();

    $rows = $run->stagedRecords()->orderBy('position')->get();

    expect($rows[0]->metadata)->toBe(['name' => ['evidence' => 'verbatim'], 'slug' => ['evidence' => 'derived']])
        ->and($rows[1]->metadata)->toBeNull();
});

it('stores no metadata on a run without field metadata', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = metadataGenerator()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();

    expect($run->stagedRecords()->sole()->metadata)->toBeNull();
});

it('stores the metadata of rows staged on the queue', function () {
    AiGenerator::fake(['name' => ev('A', 'derived'), 'slug' => ev('a')]);

    $run = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Create::records())
        ->stageQueued();

    expect($run->stagedRecords()->sole()->metadata)->toBe(['name' => ['evidence' => 'derived'], 'slug' => ['evidence' => 'verbatim']]);
});

it('replaces the metadata of revised rows on refine and keeps the others', function () {
    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => ev('A'), 'slug' => ev('a')],
        ['_index' => 1, 'name' => ev('B'), 'slug' => ev('b')],
        ['_index' => 2, 'name' => ev('C'), 'slug' => ev('c')],
    ], 'failed' => []]);

    $staged = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']]))
        ->resultsTo(Create::records())
        ->stageInline();
    $rows = $staged->stagedRecords()->orderBy('position')->get();
    $rows[0]->update(['draft_comment' => 'Longer']);
    $rows[1]->update(['draft_comment' => 'Drop it']);

    AiGeneratorFake::reset();
    AiGenerator::fake(['records' => [
        ['_row' => $rows[0]->id, 'name' => ev('Alpha', 'derived'), 'slug' => ev('alpha', 'derived')],
        ['_row' => $rows[1]->id, 'name' => null, 'slug' => ev('b', 'derived')],
    ], 'failed' => []]);

    metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([])->perCall(10))
        ->resultsTo(Create::records())
        ->refine($staged, 'm');

    expect($rows[0]->fresh()->metadata)->toBe(['name' => ['evidence' => 'derived'], 'slug' => ['evidence' => 'derived']])
        ->and($rows[1]->fresh()->metadata)->toBe(['name' => ['evidence' => 'verbatim'], 'slug' => ['evidence' => 'verbatim']])
        ->and($rows[2]->fresh()->metadata)->toBe(['name' => ['evidence' => 'verbatim'], 'slug' => ['evidence' => 'verbatim']]);
});

it('hands the staged metadata to afterWritten and handlers on approve', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => ev('A', 'derived'), 'slug' => ev('a')]], 'failed' => []]);

    $written = [];
    $generator = metadataGenerator()
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()->afterWritten(function (WrittenRecord $record) use (&$written): void {
            $written[] = $record->metadata;
        }));

    $generator->commit($generator->stageInline());

    $received = [];
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => ev('ok', 'derived')]], 'failed' => []]);
    $handled = AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->fieldMetadata()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row->metadata;
        }));
    $handled->commit($handled->stageInline());

    expect($written)->toBe([['name' => ['evidence' => 'derived'], 'slug' => ['evidence' => 'verbatim']]])
        ->and($received)->toBe([['verdict' => ['evidence' => 'derived']]]);
});

it('reads the field metadata a run was staged with', function () {
    AiGenerator::fake(['records' => [], 'failed' => []]);

    $with = metadataGenerator()->fieldMetadata(ConfidenceMetadata::make())
        ->inputRows(Rows::from([['name' => 'a']]))->resultsTo(Create::records())->stageInline();
    $without = metadataGenerator()
        ->inputRows(Rows::from([['name' => 'a']]))->resultsTo(Create::records())->stageInline();

    expect(AiGenerator::stagedFieldMetadata($with))->toBeInstanceOf(ConfidenceMetadata::class)
        ->and(AiGenerator::stagedFieldMetadata($without))->toBeNull()
        ->and(AiGenerator::stagedFieldMetadata(SolarisBatchRun::start('x', null, null, 0, [], [], true, false, null)))->toBeNull();
});
