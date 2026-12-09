<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RejectingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

// Spec 62: a RejectsRow thrown while a row is written fails it with the reason
// as written — no prefix, not an error, never retried, never report()ed.

beforeEach(function () {
    Sleep::fake();
    Exceptions::fake();
    AiGeneratorFake::reset();
    RejectingRowHandler::reset();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    AiGeneratorFake::reset();
    SeedCategory::flushEventListeners();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function rejectionVerdictGenerator(Handle $handle, array $names = ['a', 'b', 'c'], int $perCall = 10): AiGenerator
{
    EchoGeneratorFake::using(fn (array $rows): array => [
        'records' => array_map(
            fn (array $row): array => ['_index' => $row['_index'], 'verdict' => 'ok-'.$row['name']],
            $rows,
        ),
        'failed' => [],
    ]);

    return AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()])
        ->inputRows(Rows::from(array_map(fn (string $name): array => ['name' => $name], $names))->perCall($perCall))
        ->resultsTo($handle);
}

function rejectionProblem(): SolarisBatchProblem
{
    return SolarisBatchProblem::query()->where('type', 'failure')->sole();
}

// ── Handlers ─────────────────────────────────────────────────────

it('fails a row a per-row handler rejects with the reason as written, without retrying or reporting it', function () {
    $calls = [];

    $summary = rejectionVerdictGenerator(Handle::using(function (RowResult $row) use (&$calls): void {
        $calls[] = $row->index;

        if ($row->index === 1) {
            throw RowRejected::because('A user with email b@x.test already exists.');
        }
    })->tries(3))->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(1)
        ->and($calls)->toBe([0, 1, 2])
        ->and(rejectionProblem()->reason)->toBe('A user with email b@x.test already exists.')
        ->and(rejectionProblem()->is_error)->toBeFalse()
        ->and(rejectionProblem()->displayReason())->toBe('A user with email b@x.test already exists.')
        ->and(rejectionProblem()->input)->toBe(['name' => 'b']);
    Exceptions::assertNothingReported();
});

it('fails the whole chunk a bulk handler rejects with its reason, tried once', function () {
    $calls = 0;

    $summary = rejectionVerdictGenerator(Handle::bulk(function (array $rows) use (&$calls): void {
        $calls++;

        throw RowRejected::because('This import was already done.');
    })->tries(3))->runInline(Inline::make()->track());

    $problems = SolarisBatchProblem::query()->where('type', 'failure')->get();

    expect($summary->succeeded)->toBe(0)
        ->and($summary->failed)->toBe(3)
        ->and($calls)->toBe(1)
        ->and($problems->pluck('reason')->unique()->all())->toBe(['This import was already done.'])
        ->and($problems->pluck('is_error')->unique()->all())->toBe([false]);
    Exceptions::assertNothingReported();
});

it('keeps a plain handler exception prefixed, an error, retried and reported', function () {
    $calls = 0;

    $summary = rejectionVerdictGenerator(Handle::using(function () use (&$calls): void {
        $calls++;

        throw new RuntimeException('database down');
    })->tries(2), names: ['a'])->runInline(Inline::make()->track());

    expect($summary->failed)->toBe(1)
        ->and($calls)->toBe(2)
        ->and(rejectionProblem()->reason)->toBe('handler error: database down')
        ->and(rejectionProblem()->is_error)->toBeTrue();
    Exceptions::assertReportedCount(1);
});

it('fails a row a queued class handler rejects, tried once and not reported', function () {
    config()->set('queue.default', 'sync');
    RejectingRowHandler::reset(['b']);

    $run = rejectionVerdictGenerator(Handle::using(RejectingRowHandler::class)->tries(3))
        ->eventSource('q-reject')
        ->runQueued();

    expect($run->refresh()->succeeded)->toBe(2)
        ->and($run->failed)->toBe(1)
        ->and(RejectingRowHandler::$calls)->toBe(3)
        ->and(rejectionProblem()->reason)->toBe('A user named b already exists.')
        ->and(rejectionProblem()->is_error)->toBeFalse();
    Exceptions::assertNothingReported();
});

// ── Create / Update writes ───────────────────────────────────────

it('fails a created row a model observer rejects with the reason as written', function () {
    SeedCategory::creating(function (SeedCategory $category): void {
        if ($category->name === 'Taken') {
            throw RowRejected::because('The category Taken already exists.');
        }
    });

    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'Fresh'], ['_index' => 1, 'name' => 'Taken']],
        'failed' => [],
    ]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['Fresh'])
        ->and(rejectionProblem()->reason)->toBe('The category Taken already exists.')
        ->and(rejectionProblem()->is_error)->toBeFalse();
    Exceptions::assertNothingReported();
});

it('keeps a plain exception from a model observer a write error', function () {
    SeedCategory::creating(fn () => throw new RuntimeException('constraint violated'));

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'Fresh']], 'failed' => []]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect($summary->failed)->toBe(1)
        ->and(rejectionProblem()->reason)->toBe('write error: constraint violated')
        ->and(rejectionProblem()->is_error)->toBeTrue();
});

it('fails an updated row a model observer rejects with the reason as written', function () {
    $one = SeedCategory::create(['name' => 'one']);
    $two = SeedCategory::create(['name' => 'two']);

    SeedCategory::updating(function (SeedCategory $category): void {
        if ($category->slug === 'locked') {
            throw RowRejected::because('This category is locked.');
        }
    });

    AiGenerator::fake([
        'records' => [['id' => $one->id, 'slug' => 'one'], ['id' => $two->id, 'slug' => 'locked']],
        'failed' => [],
    ]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['slug'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')))
        ->resultsTo(Update::records())
        ->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and($two->refresh()->slug)->toBeNull()
        ->and(rejectionProblem()->reason)->toBe('This category is locked.')
        ->and(rejectionProblem()->is_error)->toBeFalse()
        ->and(rejectionProblem()->identifier)->toBe((string) $two->id);
    Exceptions::assertNothingReported();
});

it('fails a created row a model observer rejects on the queued worker', function () {
    config()->set('queue.default', 'sync');

    SeedCategory::creating(function (SeedCategory $category): void {
        if ($category->name === 'Taken') {
            throw RowRejected::because('The category Taken already exists.');
        }
    });

    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'Fresh'], ['_index' => 1, 'name' => 'Taken']],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->eventSource('q-reject-create')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->runQueued();

    expect($run->refresh()->succeeded)->toBe(1)
        ->and($run->failed)->toBe(1)
        ->and(rejectionProblem()->reason)->toBe('The category Taken already exists.')
        ->and(rejectionProblem()->is_error)->toBeFalse();
    Exceptions::assertNothingReported();
});

// ── Hooks ────────────────────────────────────────────────────────

it('keeps a rejection from afterWritten a hook error: the row is written already', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'Fresh']], 'failed' => []]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records()->afterWritten(fn (WrittenRecord $record) => throw RowRejected::because('too late')))
        ->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(0)
        ->and($summary->hookErrors)->toBe(1)
        ->and(SolarisBatchProblem::query()->where('type', 'hook_error')->sole()->reason)->toBe('row hook error: too late');
});
