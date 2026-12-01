<?php

use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\ResultValue;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\CompositeBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\SummaryResults;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\UuidSubject;

beforeEach(function () {
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
    });

    Schema::dropIfExists('uuid_subjects');
    Schema::create('uuid_subjects', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->string('name')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Relation::requireMorphMap(false);
    Relation::morphMap([], false);
    Schema::dropIfExists('seed_categories');
    Schema::dropIfExists('uuid_subjects');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function resultsSinkRun(): SolarisBatchRun
{
    return SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing]);
}

it('accumulates results in memory across outcomes', function () {
    $sink = new InMemoryBatchSink;
    $a = ResultValue::fromReturn(0, 'a', 'one');
    $b = ResultValue::fromReturn(1, null, ['x' => 1]);

    $sink->record(new BatchOutcome(1, [], results: [$a]));
    $sink->record(new BatchOutcome(1, [], results: [$b]));
    $sink->record(new BatchOutcome(0, []));

    expect($sink->results())->toBe([$a, $b])
        ->and($sink->succeeded())->toBe(2);
});

it('defaults an outcome to no results', function () {
    expect((new BatchOutcome(1, []))->results)->toBe([])
        ->and((new InMemoryBatchSink)->results())->toBe([]);
});

it('persists results with morph subject columns and encoded values', function () {
    $run = resultsSinkRun();
    $category = SeedCategory::create(['name' => 'A']);
    $uuid = UuidSubject::create(['name' => 'U']);

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(3, [], results: [
        ResultValue::fromModel(0, 'cat', $category),
        ResultValue::fromModel(1, null, $uuid),
        ResultValue::fromReturn(2, 'v', ['score' => 7, 'ref' => $category]),
        ResultValue::fromReturn(3, null, null),
    ]));

    $rows = SolarisBatchResult::query()->where('batch_run_id', $run->id)->orderBy('index')->get();

    expect($rows)->toHaveCount(4)
        ->and($rows[0]->key)->toBe('cat')
        ->and($rows[0]->subject_type)->toBe($category->getMorphClass())
        ->and($rows[0]->subject_id)->toBe((string) $category->getKey())
        ->and($rows[0]->value)->toBeNull()
        ->and($rows[0]->subject->is($category))->toBeTrue()
        ->and($rows[1]->subject_type)->toBe($uuid->getMorphClass())
        ->and($rows[1]->subject_id)->toBe($uuid->getKey())
        ->and($rows[1]->subject->is($uuid))->toBeTrue()
        ->and($rows[2]->subject_type)->toBeNull()
        ->and($rows[2]->subject_id)->toBeNull()
        ->and($rows[2]->value)->toBe(['score' => 7, 'ref' => ['type' => $category->getMorphClass(), 'id' => (string) $category->getKey()]])
        ->and($rows[3]->getRawOriginal('value'))->toBeNull()
        ->and($rows[0]->created_at)->not->toBeNull()
        ->and($run->refresh()->succeeded)->toBe(3);
});

it('persists scalar values', function () {
    $run = resultsSinkRun();

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(2, [], results: [
        ResultValue::fromReturn(0, null, 'text'),
        ResultValue::fromReturn(1, null, 12),
    ]));

    expect(SolarisBatchResult::query()->orderBy('index')->pluck('value')->all())->toBe(['text', 12]);
});

it('does not touch the results table when the outcome has no results', function () {
    $run = resultsSinkRun();
    Schema::drop(FilamentSolaris::config()->getBatchResultsTable());
    Exceptions::fake();

    DB::enableQueryLog();
    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(2, [new FailedRecord(0, 'bad', ['a' => 1])]));
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    DB::disableQueryLog();

    expect($queries)->not->toContain(FilamentSolaris::config()->getBatchResultsTable())
        ->and($run->refresh()->succeeded)->toBe(2)
        ->and($run->failed)->toBe(1);
    Exceptions::assertNothingReported();
});

it('reports a failed results insert without failing the outcome', function () {
    $run = resultsSinkRun();
    Schema::drop(FilamentSolaris::config()->getBatchResultsTable());
    Exceptions::fake();

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(1, [new FailedRecord(1, 'bad', ['a' => 1])], results: [
        ResultValue::fromReturn(0, null, 'x'),
    ]));

    Exceptions::assertReported(QueryException::class);
    expect($run->refresh()->succeeded)->toBe(1)
        ->and($run->failed)->toBe(1)
        ->and($run->failures()->count())->toBe(1);
});

it('stores falsy values as json, not null', function () {
    $run = resultsSinkRun();

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(4, [], results: [
        ResultValue::fromReturn(0, null, false),
        ResultValue::fromReturn(1, null, 0),
        ResultValue::fromReturn(2, null, ''),
        ResultValue::fromReturn(3, null, []),
    ]));

    $rows = SolarisBatchResult::query()->orderBy('index')->get();

    expect($rows->map(fn (SolarisBatchResult $row) => $row->getRawOriginal('value'))->all())->toBe(['false', '0', '""', '[]'])
        ->and($rows->pluck('value')->all())->toBe([false, 0, '', []]);
});

it('stores an unsaved model without a subject', function () {
    $run = resultsSinkRun();

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(1, [], results: [
        ResultValue::fromModel(0, null, new SeedCategory(['name' => 'x'])),
    ]));

    $row = SolarisBatchResult::query()->sole();

    expect($row->subject_type)->toBeNull()
        ->and($row->subject_id)->toBeNull();
});

it('forwards results through the composite sink', function () {
    $run = resultsSinkRun();
    $memory = new InMemoryBatchSink;
    $result = ResultValue::fromReturn(0, 'k', 'v');

    (new CompositeBatchSink([$memory, new DatabaseBatchSink($run->id)]))
        ->record(new BatchOutcome(1, [], results: [$result]));

    expect($memory->results())->toBe([$result])
        ->and($run->results()->count())->toBe(1);
});

it('isolates a failed results insert in a savepoint so the outer transaction keeps working', function () {
    $run = resultsSinkRun();
    Schema::drop(FilamentSolaris::config()->getBatchResultsTable());
    Exceptions::fake();
    $rolledBack = [];
    Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use (&$rolledBack) {
        $rolledBack[] = $event->connection->transactionLevel();
    });

    DB::transaction(function () use ($run) {
        (new DatabaseBatchSink($run->id))->record(new BatchOutcome(1, [], results: [
            ResultValue::fromReturn(0, null, 'x'),
        ]));

        // The outer transaction is still usable after the caught failure.
        SolarisBatchRun::query()->whereKey($run->id)->update(['action_name' => 'after']);
    });

    Exceptions::assertReported(QueryException::class);
    // Only the inner savepoint was rolled back (back to level 1), never the outer transaction.
    expect($rolledBack)->toBe([1])
        ->and(DB::transactionLevel())->toBe(0)
        ->and($run->refresh()->action_name)->toBe('after')
        ->and($run->succeeded)->toBe(1);
});

it('isolates a failed summary read in a savepoint so the outer transaction keeps working', function () {
    $run = resultsSinkRun();
    Schema::drop(FilamentSolaris::config()->getBatchResultsTable());
    Exceptions::fake();
    $rolledBack = [];
    Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use (&$rolledBack) {
        $rolledBack[] = $event->connection->transactionLevel();
    });
    $fallback = [ResultValue::fromReturn(0, null, 'mem')];

    $read = DB::transaction(function () use ($run, $fallback) {
        $read = SummaryResults::fromTable($run->id, $fallback);
        SolarisBatchRun::query()->whereKey($run->id)->update(['action_name' => 'after']);

        return $read;
    });

    Exceptions::assertReported(QueryException::class);
    expect($read)->toBe([$fallback, false])
        ->and($rolledBack)->toBe([1])
        ->and(DB::transactionLevel())->toBe(0)
        ->and($run->refresh()->action_name)->toBe('after');
});

it('skips and reports a result whose subject is not in an enforced morph map, storing the others', function () {
    $run = resultsSinkRun();
    $mapped = SeedCategory::create(['name' => 'mapped']);
    $unmapped = UuidSubject::create(['name' => 'unmapped']);
    Relation::enforceMorphMap(['seed_category' => SeedCategory::class]);
    Exceptions::fake();

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(2, [], results: [
        ResultValue::fromModel(0, null, $mapped),
        ResultValue::fromModel(1, null, $unmapped),
    ]));

    Exceptions::assertReported(ClassMorphViolationException::class);
    $row = SolarisBatchResult::query()->sole();
    expect($row->index)->toBe(0)
        ->and($row->subject_type)->toBe('seed_category')
        ->and($row->subject->is($mapped))->toBeTrue();
});
