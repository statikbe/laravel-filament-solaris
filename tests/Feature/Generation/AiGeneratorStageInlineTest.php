<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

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
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/**
 * @return array<int, array{position: int, status: string, source: mixed, proposed: mixed, reason: ?string}>
 */
function stagedRows(SolarisBatchRun $run): array
{
    return $run->stagedRecords()->orderBy('position')->get()
        ->map(fn (SolarisStagedRecord $row): array => [
            'position' => $row->position,
            'status' => $row->status->value,
            'source' => $row->source,
            'proposed' => $row->proposed,
            'reason' => $row->reason,
        ])
        ->all();
}

/**
 * Each staged row's model identity ([source_type, source_key]), by position.
 *
 * @return array<int, array{0: string, 1: string}|null>
 */
function stagedIdentities(SolarisBatchRun $run): array
{
    return $run->stagedRecords()->orderBy('position')->get()
        ->map(fn (SolarisStagedRecord $row): ?array => $row->sourceIdentity())
        ->all();
}

// ── Records loop ────────────────────────────────────────────────

it('stages a batched create run instead of writing it', function () {
    AiGenerator::fakeEach([
        ['records' => [['_index' => 1, 'name' => 'B'], ['_index' => 0, 'name' => 'A']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Upper-case them.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageInline();

    expect($run)->toBeInstanceOf(SolarisBatchRun::class)
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->fresh()->finished_at)->toBeNull()
        ->and($run->total)->toBe(3)
        ->and(SeedCategory::query()->count())->toBe(0)
        ->and(stagedRows($run))->toBe([
            ['position' => 0, 'status' => 'ready', 'source' => ['name' => 'a'], 'proposed' => ['name' => 'A'], 'reason' => null],
            ['position' => 1, 'status' => 'ready', 'source' => ['name' => 'b'], 'proposed' => ['name' => 'B'], 'reason' => null],
            ['position' => 2, 'status' => 'ready', 'source' => ['name' => 'c'], 'proposed' => ['name' => 'C'], 'reason' => null],
        ]);
});

it('stages AI failures, skipped rows and a failed chunk with their reasons', function () {
    EchoGeneratorFake::using(function (array $rows): array {
        if ($rows[0]['name'] === 'e') {
            throw new RuntimeException('provider down');
        }

        // chunk [a, b]: a → failed[], b → written; chunk [c, d]: c skipped by the AI; chunk [e]: the call fails
        return $rows[0]['name'] === 'a'
            ? ['records' => [['_index' => 1, 'name' => 'B']], 'failed' => [['identifier' => '0', 'reason' => 'not a company']]]
            : ['records' => [['_index' => 1, 'name' => 'D']], 'failed' => []];
    });

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd'], ['name' => 'e']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageInline();

    $rows = stagedRows($run);

    expect(array_column($rows, 'position'))->toBe([0, 1, 2, 3, 4])
        ->and(array_column($rows, 'status'))->toBe(['failed', 'ready', 'failed', 'ready', 'failed'])
        ->and($rows[0]['reason'])->toBe('not a company')
        ->and($rows[0]['source'])->toBe(['name' => 'a'])
        ->and($rows[0]['proposed'])->toBeNull()
        ->and($rows[2]['reason'])->toBe('no response from AI')
        ->and($rows[2]['source'])->toBe(['name' => 'c'])
        ->and($rows[4]['reason'])->toContain('provider down')
        ->and($rows[4]['source'])->toBe(['name' => 'e'])
        ->and(SeedCategory::query()->count())->toBe(0)
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged);
});

it('stages a batched update at the source positions, with the model key and context as source', function () {
    $models = collect(['a', 'b', 'c'])->map(fn (string $name) => SeedCategory::create(['name' => $name, 'slug' => 'slug-'.$name]));
    [$a, $b, $c] = $models->all();

    AiGenerator::fake([
        'records' => [['id' => $c->id, 'description' => 'about c'], ['id' => $a->id, 'description' => 'about a']],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name']))
        ->resultsTo(Update::records())
        ->stageInline();

    $rows = stagedRows($run);

    expect($rows)->toBe([
        ['position' => 0, 'status' => 'ready', 'source' => ['name' => 'a'], 'proposed' => ['description' => 'about a'], 'reason' => null],
        ['position' => 1, 'status' => 'failed', 'source' => ['name' => 'b'], 'proposed' => null, 'reason' => 'no response from AI'],
        ['position' => 2, 'status' => 'ready', 'source' => ['name' => 'c'], 'proposed' => ['description' => 'about c'], 'reason' => null],
    ])
        ->and(stagedIdentities($run))->toBe([
            [SeedCategory::class, (string) $a->id],
            [SeedCategory::class, (string) $b->id],
            [SeedCategory::class, (string) $c->id],
        ])
        ->and($run->fresh()->meta['staging'])->toBe(['columns' => ['description'], 'source_types' => [SeedCategory::class], 'identified_by' => 'key'])
        ->and(SeedCategory::query()->whereNotNull('description')->count())->toBe(0);
});

it('applies the sanitizers to the proposed values', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => '<b>A</b>']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->sanitize(new StripTagsSanitizer)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();

    expect($run->stagedRecords()->sole()->proposed)->toBe(['name' => 'A']);
});

it('stages only the schema fields of a returned record', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'invented', '_secret' => 'x', 'is_admin' => true]], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();

    expect($run->stagedRecords()->sole()->proposed)->toBe(['name' => 'A']);
});

it('retries a failed AI call before staging', function () {
    $call = 0;
    SolarisAgent::fake(function () use (&$call): array {
        return $call++ === 0
            ? throw RateLimitedException::forProvider('openai', 429)
            : ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []];
    });

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline(Inline::make()->retries(1));

    expect(stagedRows($run)[0]['status'])->toBe('ready')
        ->and($call)->toBe(2);
});

// ── From scratch ───────────────────────────────────────────────

it('stages a from-scratch run, its failures after the generated rows', function () {
    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'Birds'], ['_index' => 1, 'name' => 'Fish']],
        'failed' => [['identifier' => '0', 'reason' => 'ran out of ideas']],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name', 'slug'])
        ->inputRows(Rows::generate(3))
        ->resultsTo(Create::records())
        ->stageInline();

    expect(stagedRows($run))->toBe([
        ['position' => 0, 'status' => 'ready', 'source' => null, 'proposed' => ['name' => 'Birds'], 'reason' => null],
        ['position' => 1, 'status' => 'ready', 'source' => null, 'proposed' => ['name' => 'Fish'], 'reason' => null],
        ['position' => 2, 'status' => 'failed', 'source' => null, 'proposed' => null, 'reason' => 'ran out of ideas'],
    ])
        ->and($run->fresh()->total)->toBe(3)
        ->and($run->fresh()->meta['staging'])->toBe(['columns' => ['name', 'slug'], 'source_types' => [], 'identified_by' => 'position'])
        ->and(SeedCategory::query()->count())->toBe(0);
});

// ── One call per row ───────────────────────────────────────────

it('stages a one-call-per-row Handle run without calling the handler', function () {
    $handled = [];

    EchoGeneratorFake::using(fn (array $rows): array => $rows[0]['name'] === 'b'
        ? throw new RuntimeException('rate limited')
        : ['verdict' => 'ok-'.$rows[0]['name']]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
        ->resultsTo(Handle::using(function ($row) use (&$handled): void {
            $handled[] = $row;
        }))
        ->stageInline();

    $rows = stagedRows($run);

    expect($handled)->toBe([])
        ->and(array_column($rows, 'status'))->toBe(['ready', 'failed', 'ready'])
        ->and($rows[0]['proposed'])->toBe(['verdict' => 'ok-a'])
        ->and($rows[1]['reason'])->toBe('AI call error: rate limited')
        ->and($rows[1]['source'])->toBe(['name' => 'b'])
        ->and($rows[2]['position'])->toBe(2)
        ->and($run->fresh()->meta['staging']['columns'])->toBe(['verdict']);
});

it('stages a one-call-per-row update at the source positions', function () {
    $models = collect(['a', 'b'])->map(fn (string $name) => SeedCategory::create(['name' => $name]));

    EchoGeneratorFake::using(fn (array $rows): array => ['description' => 'about '.$rows[0]['name']]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name'])->onePerCall())
        ->resultsTo(Update::records())
        ->stageInline();

    expect(stagedRows($run))->toBe([
        ['position' => 0, 'status' => 'ready', 'source' => ['name' => 'a'], 'proposed' => ['description' => 'about a'], 'reason' => null],
        ['position' => 1, 'status' => 'ready', 'source' => ['name' => 'b'], 'proposed' => ['description' => 'about b'], 'reason' => null],
    ])
        ->and(stagedIdentities($run))->toBe([[SeedCategory::class, (string) $models[0]->id], [SeedCategory::class, (string) $models[1]->id]])
        ->and($models[0]->fresh()->description)->toBeNull();
});

it('stages a bulk Handle run without calling the handler', function () {
    $handled = 0;

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::bulk(function () use (&$handled): void {
            $handled++;
        }))
        ->stageInline();

    expect($handled)->toBe(0)
        ->and(stagedRows($run)[0]['proposed'])->toBe(['verdict' => 'ok']);
});

// ── Run lifecycle ──────────────────────────────────────────────

it('tracks the run without Inline tracking and runs no completion handlers, notification or results', function () {
    Notification::fake();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()->collectResults())
        ->stageInline(Inline::make()->onCompletion([RecordingHandler::class, NotifyOnBatchCompletion::class]));

    expect(SolarisBatchRun::query()->count())->toBe(1)
        ->and($run->exists)->toBeTrue()
        ->and(RecordingHandler::$received)->toBe([])
        ->and(SolarisBatchResult::query()->count())->toBe(0)
        ->and(SolarisBatchProblem::query()->count())->toBe(0)
        ->and($run->fresh()->meta['completionHandlers'])->toBe([RecordingHandler::class, NotifyOnBatchCompletion::class]);
    Notification::assertNothingSent();
});

it('marks the run failed when staging throws', function () {
    AiGenerator::fakeError('boom');

    expect(fn () => AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->stageInline())->toThrow(Exception::class);

    expect(SolarisBatchRun::query()->sole()->status)->toBe(BatchRunStatus::Failed);
});

it('fails the run instead of staging it when every row failed with an error', function () {
    EchoGeneratorFake::using(fn (array $rows): array => throw new RuntimeException('credit balance is too low'));

    expect(fn () => AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageInline())->toThrow(BatchGenerationException::class, 'credit balance is too low');

    expect(SolarisBatchRun::query()->sole()->status)->toBe(BatchRunStatus::Failed);
});

it('still stages a run whose rows all failed on the AI\'s own judgement', function () {
    EchoGeneratorFake::using(fn (array $rows): array => [
        'records' => [],
        'failed' => array_map(fn (array $row): array => ['identifier' => (string) $row['_index'], 'reason' => 'not a company'], $rows),
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageInline();

    expect(array_column(stagedRows($run), 'status'))->toBe(['failed', 'failed'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged);
});

it('rejects staging a single call', function () {
    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->stageInline();
})->throws(InvalidArgumentException::class, '->stageInline() needs ->resultsTo(');

it('runs the usual validation before staging', function () {
    AiGenerator::make()
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();
})->throws(InvalidArgumentException::class, 'requires ->forModel()');

// ── Review Focus 5: preview off never touches the staged table ──

it('runs inline normally without the staged records table', function () {
    Schema::drop(FilamentSolaris::config()->getBatchStagedRecordsTable());

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect($summary)->toBeInstanceOf(BatchSummary::class)
        ->and($summary->succeeded)->toBe(1)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['A'])
        ->and(SolarisBatchRun::find($summary->runId)->status)->toBe(BatchRunStatus::Completed)
        ->and(Schema::hasTable(FilamentSolaris::config()->getBatchStagedRecordsTable()))->toBeFalse();
});

// ── Unique positions and per-row source identity (fix round 1) ──

it('places a failure for an already written row after the rows instead of on top of it', function () {
    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'A']],
        'failed' => [['identifier' => '0', 'reason' => 'second thoughts']],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->stageInline();

    $rows = stagedRows($run);

    expect(array_column($rows, 'position'))->toBe([0, 1, 2])
        ->and(array_column($rows, 'status'))->toBe(['ready', 'failed', 'failed'])
        ->and($rows[1]['reason'])->toBe('no response from AI')
        ->and($rows[1]['source'])->toBe(['name' => 'b'])
        ->and($rows[2]['reason'])->toBe('second thoughts')
        ->and($rows[2]['source'])->toBeNull();
});

it('places a failure with an identifier from another chunk after the rows', function () {
    EchoGeneratorFake::using(fn (array $rows): array => [
        'records' => array_map(fn (array $row): array => ['_index' => $row['_index'], 'name' => strtoupper($row['name'])], $rows),
        // chunk 0 names identifier 2, which is a row of chunk 1 (its local _index 0), not of this chunk
        'failed' => $rows[0]['name'] === 'a' ? [['identifier' => '2', 'reason' => 'made up']] : [],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageInline();

    $rows = stagedRows($run);

    expect(array_column($rows, 'position'))->toBe([0, 1, 2, 3, 4])
        ->and(array_column($rows, 'status'))->toBe(['ready', 'ready', 'ready', 'ready', 'failed'])
        ->and($rows[2]['proposed'])->toBe(['name' => 'C'])
        ->and($rows[4]['reason'])->toBe('made up');
});

it('maps batched update keys to positions across chunks', function () {
    $models = collect(['a', 'b', 'c', 'd'])->map(fn (string $name) => SeedCategory::create(['name' => $name]));
    $firstKey = (string) $models[0]->id;

    EchoGeneratorFake::using(fn (array $rows): array => [
        'records' => array_map(fn (array $row): array => ['id' => $row['id'], 'description' => 'about '.$row['name']], array_reverse($rows)),
        // the first chunk (d, c) names a's key, a row of the second chunk
        'failed' => $rows[0]['name'] === 'd' ? [['identifier' => $firstKey, 'reason' => 'made up']] : [],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderByDesc('name'))->perCall(2))
        ->resultsTo(Update::records())
        ->stageInline();

    $rows = stagedRows($run);

    expect(array_column($rows, 'position'))->toBe([0, 1, 2, 3, 4])
        ->and(array_map(fn (array $row): ?string => $row['proposed']['description'] ?? null, $rows))
        ->toBe(['about d', 'about c', 'about b', 'about a', null])
        ->and(array_map(fn (?array $identity): ?string => $identity[1] ?? null, stagedIdentities($run)))
        ->toBe([(string) $models[3]->id, (string) $models[2]->id, (string) $models[1]->id, (string) $models[0]->id, null])
        ->and($rows[4]['reason'])->toBe('made up');
});

it('keeps each model row\'s own class in its source', function () {
    $category = SeedCategory::create(['name' => 'cat']);
    $other = StagedOtherCategory::create(['name' => 'other']);

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'x'], ['_index' => 1, 'verdict' => 'y']], 'failed' => []]);

    $run = AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from([$category, $other])->context(['name']))
        ->resultsTo(Handle::using(fn () => null))
        ->stageInline();

    $sources = array_column(stagedRows($run), 'source');

    expect($sources)->toBe([['name' => 'cat'], ['name' => 'other']])
        ->and(stagedIdentities($run))->toBe([[SeedCategory::class, (string) $category->id], [StagedOtherCategory::class, (string) $other->id]])
        ->and($run->fresh()->meta['staging']['source_types'])->toBe([SeedCategory::class, StagedOtherCategory::class]);
});

class StagedOtherCategory extends SeedCategory {}
