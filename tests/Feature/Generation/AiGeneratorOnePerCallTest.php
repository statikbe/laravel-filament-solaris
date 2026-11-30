<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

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
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function perRowVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

/**
 * A recording row seam: logs each call's prompt, files and row; answers with $answer($row).
 *
 * @param  array<int, array{prompt: string, files: array<int, File>, row: mixed}>  $calls
 */
function recordingRowSeam(array &$calls, Closure $answer): Closure
{
    return function (string $prompt, array $files, mixed $row) use (&$calls, $answer): array {
        $calls[] = ['prompt' => $prompt, 'files' => $files, 'row' => $row];

        return $answer($row);
    };
}

it('makes one call per row for Create', function () {
    $calls = [];

    $summary = AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
        ->resultsTo(Create::records())
        ->rowResponseGenerator(recordingRowSeam($calls, fn (array $row): array => ['name' => strtoupper($row['name'])]))
        ->runInline();

    expect($calls)->toHaveCount(3)
        ->and(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B', 'C'])
        ->and($summary->succeeded)->toBe(3)
        ->and($summary->failed)->toBe(0);
});

it('makes one call per row for Update', function () {
    $models = collect(['a', 'b'])->map(fn (string $name) => SeedCategory::create(['name' => $name]));
    $calls = [];

    $summary = AiGenerator::make()
        ->prompt('Describe it.')
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->onePerCall())
        ->resultsTo(Update::records())
        ->rowResponseGenerator(recordingRowSeam($calls, fn (SeedCategory $row): array => ['description' => 'about '.$row->name]))
        ->runInline();

    expect($calls)->toHaveCount(2)
        ->and($models[0]->fresh()->description)->toBe('about a')
        ->and($models[1]->fresh()->description)->toBe('about b')
        ->and($summary->succeeded)->toBe(2);
});

it('makes one call per row for Handle::using', function () {
    $calls = [];
    $received = [];

    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->rowResponseGenerator(recordingRowSeam($calls, fn (array $row): array => ['verdict' => 'ok-'.$row['name']]))
        ->runInline();

    expect($calls)->toHaveCount(3)
        ->and($received)->toHaveCount(3)
        ->and(array_map(fn (RowResult $r) => $r->index, $received))->toBe([0, 1, 2])
        ->and(array_map(fn (RowResult $r) => $r->output, $received))->toBe([['verdict' => 'ok-a'], ['verdict' => 'ok-b'], ['verdict' => 'ok-c']])
        ->and($received[1]->source)->toBe(['name' => 'b'])
        ->and($summary->succeeded)->toBe(3);
});

it('makes one call per row for Handle::bulk', function () {
    $calls = [];
    $chunks = [];

    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
        ->resultsTo(Handle::bulk(function (array $rows) use (&$chunks): void {
            $chunks[] = $rows;
        }))
        ->rowResponseGenerator(recordingRowSeam($calls, fn (array $row): array => ['verdict' => 'ok-'.$row['name']]))
        ->runInline();

    expect($calls)->toHaveCount(3)
        ->and($chunks)->toHaveCount(3)
        ->and(array_map(fn (array $chunk) => count($chunk), $chunks))->toBe([1, 1, 1])
        ->and(array_map(fn (array $chunk) => $chunk[0]->index, $chunks))->toBe([0, 1, 2])
        ->and($summary->succeeded)->toBe(3);
});

it('hands the row files to Handle but not the run-level files', function () {
    $runFile = Document::fromString('rules', 'text/plain');
    $docs = ['a' => Document::fromString('pdf-a', 'application/pdf'), 'b' => Document::fromString('pdf-b', 'application/pdf')];
    $calls = [];
    $received = [];

    AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->attachments([$runFile])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])
            ->onePerCall()
            ->attachments(fn (array $row) => $docs[$row['name']]))   // a single File is wrapped
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->rowResponseGenerator(recordingRowSeam($calls, fn (): array => ['verdict' => 'ok']))
        ->runInline();

    expect($calls[0]['files'])->toBe([$runFile, $docs['a']])
        ->and($calls[1]['files'])->toBe([$runFile, $docs['b']])
        ->and($received[0]->attachments)->toBe([$docs['a']])
        ->and($received[1]->attachments)->toBe([$docs['b']]);
});

it('sends the run-level files then the row files to the real agent call', function () {
    SolarisAgent::fake([['verdict' => 'one'], ['verdict' => 'two']]);
    $runFile = Document::fromString('rules', 'text/plain');
    $rowFile = Document::fromString('pdf', 'application/pdf');

    AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->attachments([$runFile])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall()->attachments(fn () => [$rowFile]))
        ->resultsTo(Handle::using(fn () => null))
        ->runInline();

    SolarisAgent::assertPromptedTimes(2);
    SolarisAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->attachments->all() === [$runFile, $rowFile]);
});

it('fails only the row whose attachments throw, with no AI call for it', function () {
    $calls = [];
    $received = [];

    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])
            ->onePerCall()
            ->attachments(fn (array $row) => $row['name'] === 'b' ? throw new RuntimeException('missing pdf') : []))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->rowResponseGenerator(recordingRowSeam($calls, fn (array $row): array => ['verdict' => $row['name']]))
        ->runInline();

    expect(array_map(fn (array $call) => $call['row']['name'], $calls))->toBe(['a', 'c'])
        ->and(array_map(fn (RowResult $r) => $r->index, $received))->toBe([0, 2])
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(1);
});

it('fails the row whose attachments closure returns something other than files', function () {
    $calls = [];

    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])
            ->onePerCall()
            ->attachments(fn (array $row) => $row['name'] === 'a' ? ['not a file'] : 'nope'))
        ->resultsTo(Handle::using(fn () => null))
        ->rowResponseGenerator(recordingRowSeam($calls, fn (): array => ['verdict' => 'x']))
        ->runInline(Inline::make()->track());

    $reasons = SolarisBatchProblem::query()->where('type', 'failure')->orderBy('identifier')->pluck('reason')->all();

    expect($calls)->toBe([])
        ->and($summary->failed)->toBe(2)
        ->and($reasons)->toHaveCount(2)
        ->and($reasons[0])->toStartWith('attachments error: ')->toContain('string')
        ->and($reasons[1])->toStartWith('attachments error: ')->toContain('string');
});

it('fails only the row whose AI call errors', function () {
    $received = [];

    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->rowResponseGenerator(fn (string $prompt, array $files, array $row): array => $row['name'] === 'b'
            ? throw new RuntimeException('rate limited')
            : ['verdict' => $row['name']])
        ->runInline();

    expect(array_map(fn (RowResult $r) => $r->index, $received))->toBe([0, 2])
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(1);
});

it('calls afterChunkWritten and Handle::bulk once per row', function () {
    $chunks = [];

    AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall())
        ->resultsTo(Create::records()->afterChunkWritten(function (array $records) use (&$chunks): void {
            $chunks[] = $records;
        }))
        ->rowResponseGenerator(fn (string $prompt, array $files, array $row): array => ['name' => $row['name']])
        ->runInline();

    expect($chunks)->toHaveCount(2)
        ->and(array_map(fn (array $chunk) => count($chunk), $chunks))->toBe([1, 1])
        ->and(array_map(fn (array $chunk) => $chunk[0]->identifier, $chunks))->toBe([0, 1]);
});

it('succeeds with an empty fake response', function () {
    $received = [];

    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }))
        ->rowResponseGenerator(fn (): array => [])
        ->runInline();

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(0)
        ->and($received[0]->output)->toBe([]);
});

it('uses the context columns and no batch instructions in the prompt', function () {
    SolarisAgent::fake([['verdict' => 'ok']]);

    AiGenerator::make()
        ->prompt('Judge the supplier.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['supplier' => 'Acme', 'secret' => 'hidden']])->onePerCall()->context(['supplier']))
        ->resultsTo(Handle::using(fn () => null))
        ->runInline();

    SolarisAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->contains('Judge the supplier.')
        && $prompt->contains('## Record')
        && $prompt->contains('Acme')
        && ! $prompt->contains('hidden')
        && ! $prompt->contains('## Records')
        && ! $prompt->contains('_index')
        && ! $prompt->contains('failed'));
});

it('persists attachments and AI call failures on a tracked run', function () {
    $summary = AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])
            ->onePerCall()
            ->attachments(fn (array $row) => $row['name'] === 'a' ? throw new RuntimeException('no pdf') : []))
        ->resultsTo(Handle::using(fn () => null))
        ->rowResponseGenerator(fn (string $prompt, array $files, array $row): array => $row['name'] === 'b'
            ? throw new RuntimeException('boom')
            : ['verdict' => 'ok'])
        ->runInline(Inline::make()->track());

    $problems = SolarisBatchProblem::query()->where('type', 'failure')->orderBy('identifier')->get();

    expect($summary->failed)->toBe(2)
        ->and($summary->succeeded)->toBe(1)
        ->and($problems->pluck('identifier')->map(fn ($id) => (string) $id)->all())->toBe(['0', '1'])
        ->and($problems->pluck('reason')->all())->toBe(['attachments error: no pdf', 'AI call error: boom']);
});

it('rejects the batched response seam on a per-row run', function () {
    AiGenerator::make()
        ->prompt('Check.')
        ->schema(perRowVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']])->onePerCall())
        ->resultsTo(Handle::using(fn () => null))
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray(['records' => [], 'failed' => []]))
        ->runInline();
})->throws(LogicException::class, 'rowResponseGenerator');

it('propagates a prompt that throws instead of failing the row', function () {
    $calls = [];

    expect(function () use (&$calls): void {
        AiGenerator::make()
            ->prompt(fn (array $rows): string => $rows[0]['name'] === 'b' ? throw new RuntimeException('bad prompt') : 'Check.')
            ->schema(perRowVerdictSchema())
            ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
            ->resultsTo(Handle::using(fn () => null))
            ->rowResponseGenerator(recordingRowSeam($calls, fn (): array => ['verdict' => 'ok']))
            ->runInline(Inline::make()->track());
    })->toThrow(RuntimeException::class, 'bad prompt');

    expect($calls)->toHaveCount(1)
        ->and(SolarisBatchProblem::query()->where('reason', 'like', 'AI call error:%')->count())->toBe(0);
});
