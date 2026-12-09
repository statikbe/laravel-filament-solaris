<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\PerRowSource;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\SourceRows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

// Spec 62: with ->context([...]) a row that has none of the context columns
// fails before the AI call; a row with at least one is sent as today.

beforeEach(function () {
    Sleep::fake();
    AiGeneratorFake::reset();
    RecordingRowHandler::reset();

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
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function guardReason(): string
{
    return 'none of the prompt context columns (name, email) are in this row';
}

/** The mixed source: row 1 has none of the context columns, row 2 only one of them. */
function guardRows(): array
{
    return [
        ['name' => 'a', 'email' => 'a@x.test'],
        ['note' => 'nothing useful'],
        ['email' => 'c@x.test'],
    ];
}

/**
 * Echo every sent row back as a verdict, and keep the rows each call sent.
 *
 * @param  array<int, array<int, array<string, mixed>>>  $sent
 */
function guardEcho(array &$sent): void
{
    EchoGeneratorFake::using(function (array $rows) use (&$sent): array {
        $sent[] = $rows;

        if (isset($rows[0]['_index'])) {
            return ['records' => array_map(fn (array $row): array => ['_index' => $row['_index'], 'verdict' => 'ok'], $rows), 'failed' => []];
        }

        return ['verdict' => 'ok'];
    });
}

function guardGenerator(SourceRows|PerRowSource $rows, ?Handle $handle = null): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Judge them.')
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows($rows)
        ->resultsTo($handle ?? Handle::using(RecordingRowHandler::class));
}

function guardProblems(): array
{
    return SolarisBatchProblem::query()->where('type', 'failure')->orderBy('id')->get()
        ->map(fn (SolarisBatchProblem $p): array => [$p->identifier, $p->reason, $p->is_error])
        ->all();
}

/** @return array<int, array{0: int, 1: string, 2: ?string, 3: bool}> */
function guardStagedRows(SolarisBatchRun $run): array
{
    return $run->stagedRecords()->orderBy('position')->get()
        ->map(fn (SolarisStagedRecord $row): array => [$row->position, $row->status->value, $row->reason, $row->is_error])
        ->all();
}

// ── Inline ───────────────────────────────────────────────────────

it('fails a row with none of the context columns before the call and sends the others, a partial match included', function () {
    $sent = [];
    guardEcho($sent);

    $summary = guardGenerator(Rows::from(guardRows())->context(['name', 'email']))->runInline(Inline::make()->track());

    expect($sent)->toBe([[
        ['name' => 'a', 'email' => 'a@x.test', '_index' => 0],
        ['email' => 'c@x.test', '_index' => 2],
    ]])
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(1)
        ->and(array_map(fn (RowResult $row): int => $row->index, RecordingRowHandler::$received))->toBe([0, 2])
        ->and(guardProblems())->toBe([['1', guardReason(), false]]);
});

it('makes no AI call for a chunk whose rows all miss the context columns', function () {
    $sent = [];
    guardEcho($sent);

    $summary = guardGenerator(Rows::from([['note' => 'x'], ['note' => 'y'], ['name' => 'c']])->context(['name', 'email'])->perCall(2))
        ->runInline(Inline::make()->track());

    expect($sent)->toBe([[['name' => 'c', '_index' => 0]]])
        ->and($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(2)
        ->and(guardProblems())->toBe([['0', guardReason(), false], ['1', guardReason(), false]]);
    AiGenerator::assertCalledTimes(1);
});

it('makes no AI call at all when no row has a context column', function () {
    AiGenerator::fake(['records' => [], 'failed' => []]);

    $summary = guardGenerator(Rows::from([['note' => 'x']])->context(['name']))->runInline();

    expect($summary->failed)->toBe(1)
        ->and($summary->succeeded)->toBe(0);
    AiGenerator::assertNotCalled();
});

it('guards one-call-per-row runs without calling the AI for the missing row', function () {
    $sent = [];
    guardEcho($sent);

    $summary = guardGenerator(Rows::from(guardRows())->context(['name', 'email'])->onePerCall())->runInline(Inline::make()->track());

    expect($sent)->toBe([[['name' => 'a', 'email' => 'a@x.test']], [['email' => 'c@x.test']]])
        ->and($summary->succeeded)->toBe(2)
        ->and(guardProblems())->toBe([['1', guardReason(), false]]);
});

it('guards a create run with chunk-local identifiers', function () {
    $sent = [];
    EchoGeneratorFake::using(function (array $rows) use (&$sent): array {
        $sent[] = $rows;

        return ['records' => array_map(fn (array $row): array => ['_index' => $row['_index'], 'name' => strtoupper($row['name'])], $rows), 'failed' => []];
    });

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['note' => 'x'], ['name' => 'c']])->context(['name']))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'C'])
        ->and($summary->failed)->toBe(1)
        ->and(guardProblems())->toBe([['1', 'none of the prompt context columns (name) are in this row', false]]);
});

it('guards model rows of an update run on their attributes, keyed by primary key', function () {
    $a = SeedCategory::create(['name' => 'a', 'slug' => 'a']);
    $b = SeedCategory::create(['name' => 'b']);
    $sent = [];
    EchoGeneratorFake::using(function (array $rows) use (&$sent): array {
        $sent[] = $rows;

        return ['records' => array_map(fn (array $row): array => ['id' => $row['id'], 'description' => 'about '.$row['slug']], $rows), 'failed' => []];
    });

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->select(['id', 'slug'])->orderBy('id'))->context(['slug']))
        ->resultsTo(Update::records())
        ->runInline(Inline::make()->track());

    expect($sent)->toBe([[['slug' => 'a', 'id' => $a->id], ['slug' => null, 'id' => $b->id]]])
        ->and($summary->succeeded)->toBe(2);

    // A select without the context column: the row has none of it.
    $sent = [];
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->select(['id', 'name'])->orderBy('id'))->context(['slug']))
        ->resultsTo(Update::records())
        ->runInline();

    expect($sent)->toBe([])
        ->and($summary->failed)->toBe(2);
});

it('sends every row when no context columns are set', function () {
    $sent = [];
    guardEcho($sent);

    $summary = guardGenerator(Rows::from([['note' => 'x'], ['other' => 'y']]))->runInline();

    expect($sent)->toBe([[['note' => 'x', '_index' => 0], ['other' => 'y', '_index' => 1]]])
        ->and($summary->succeeded)->toBe(2);
});

it('leaves a from-scratch run alone', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->runInline();

    expect($summary->succeeded)->toBe(2);
    AiGenerator::assertCalledTimes(1);
});

// ── Queued ───────────────────────────────────────────────────────

it('guards a queued batched run: a mixed chunk sends only its matching rows', function () {
    $sent = [];
    guardEcho($sent);

    $run = guardGenerator(Rows::from(guardRows())->context(['name', 'email']))->eventSource('q-guard')->runQueued();

    expect($sent)->toBe([[
        ['name' => 'a', 'email' => 'a@x.test', '_index' => 0],
        ['email' => 'c@x.test', '_index' => 2],
    ]])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(2)
        ->and($run->failed)->toBe(1)
        ->and(array_map(fn (RowResult $row): int => $row->index, RecordingRowHandler::$received))->toBe([0, 2])
        ->and(guardProblems())->toBe([['1', guardReason(), false]]);
});

it('makes no AI call for a queued chunk whose rows all miss the context columns', function () {
    $sent = [];
    guardEcho($sent);

    $run = guardGenerator(Rows::from([['note' => 'x'], ['note' => 'y'], ['name' => 'c']])->context(['name', 'email'])->perCall(2))
        ->eventSource('q-guard')
        ->runQueued();

    expect($sent)->toBe([[['name' => 'c', '_index' => 0]]])
        ->and($run->refresh()->succeeded)->toBe(1)
        ->and($run->failed)->toBe(2)
        ->and(guardProblems())->toBe([['0', guardReason(), false], ['1', guardReason(), false]]);
    AiGenerator::assertCalledTimes(1);
});

it('guards a queued one-call-per-row run without a job or call for the missing row', function () {
    $sent = [];
    guardEcho($sent);

    $run = guardGenerator(Rows::from(guardRows())->context(['name', 'email'])->onePerCall())->eventSource('q-guard')->runQueued();

    expect($sent)->toBe([[['name' => 'a', 'email' => 'a@x.test']], [['email' => 'c@x.test']]])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(2)
        ->and($run->failed)->toBe(1)
        ->and(guardProblems())->toBe([['1', guardReason(), false]]);
});

// ── Staged ───────────────────────────────────────────────────────

it('stages a row with none of the context columns as failed, not an error, without sending it', function () {
    $sent = [];
    guardEcho($sent);

    $run = guardGenerator(Rows::from(guardRows())->context(['name', 'email']))->stageInline();

    expect($sent)->toBe([[
        ['name' => 'a', 'email' => 'a@x.test', '_index' => 0],
        ['email' => 'c@x.test', '_index' => 2],
    ]])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(guardStagedRows($run))->toBe([
            [0, 'ready', null, false],
            [1, 'failed', guardReason(), false],
            [2, 'ready', null, false],
        ]);
});

it('stages a run whose rows all miss the context columns for review, not as failed', function () {
    AiGenerator::fake(['records' => [], 'failed' => []]);

    $run = guardGenerator(Rows::from([['note' => 'x']])->context(['name']))->stageInline();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(guardStagedRows($run))->toBe([[0, 'failed', 'none of the prompt context columns (name) are in this row', false]]);
    AiGenerator::assertNotCalled();
});

it('stages one-call-per-row rows behind the guard', function () {
    $sent = [];
    guardEcho($sent);

    $run = guardGenerator(Rows::from(guardRows())->context(['name', 'email'])->onePerCall())->stageInline();

    expect($sent)->toHaveCount(2)
        ->and(guardStagedRows($run))->toBe([
            [0, 'ready', null, false],
            [1, 'failed', guardReason(), false],
            [2, 'ready', null, false],
        ]);
});

it('stages on the queue behind the guard, batched and one call per row', function (bool $onePerCall) {
    $user = NotifiableUser::create(['name' => 'Stager', 'email' => 'guard@x.test', 'password' => 'x']);
    $sent = [];
    guardEcho($sent);

    $rows = Rows::from(guardRows())->context(['name', 'email']);

    $run = guardGenerator($onePerCall ? $rows->onePerCall() : $rows)->forUser($user)->stageQueued();

    expect($sent)->toBe($onePerCall
        ? [[['name' => 'a', 'email' => 'a@x.test']], [['email' => 'c@x.test']]]
        : [[['name' => 'a', 'email' => 'a@x.test', '_index' => 0], ['email' => 'c@x.test', '_index' => 2]]])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(guardStagedRows($run))->toBe([
            [0, 'ready', null, false],
            [1, 'failed', guardReason(), false],
            [2, 'ready', null, false],
        ]);
})->with(['batched' => false, 'one per call' => true]);
