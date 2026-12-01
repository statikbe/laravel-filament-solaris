<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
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
    Schema::dropIfExists('seed_categories');
    Schema::dropIfExists('uuid_subjects');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function resultRun(): SolarisBatchRun
{
    return SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Processing]);
}

it('relates a result to its run and the run to its results', function () {
    $run = resultRun();
    $result = SolarisBatchResult::create(['batch_run_id' => $run->id, 'index' => 0, 'key' => 'a', 'value' => 'x']);

    expect($result->run->is($run))->toBeTrue()
        ->and($run->results)->toHaveCount(1)
        ->and($run->results->first()->is($result))->toBeTrue();
});

it('round-trips arrays and scalars through the json value cast', function (mixed $value) {
    $run = resultRun();
    $result = SolarisBatchResult::create(['batch_run_id' => $run->id, 'index' => 1, 'value' => $value]);

    expect($result->refresh()->value)->toEqual($value);
})->with([
    'array' => [['a' => 1, 'b' => ['c', 'd']]],
    'string' => ['hello'],
    'int' => [42],
    'bool' => [true],
    'float' => [1.5],
]);

it('allows a null key, value and subject', function () {
    $result = SolarisBatchResult::create(['batch_run_id' => resultRun()->id, 'index' => 0]);

    expect($result->refresh()->key)->toBeNull()
        ->and($result->value)->toBeNull()
        ->and($result->subject)->toBeNull();
});

it('resolves an int-key subject', function () {
    $category = SeedCategory::create(['name' => 'A']);
    $result = SolarisBatchResult::create([
        'batch_run_id' => resultRun()->id,
        'index' => 0,
        'subject_type' => SeedCategory::class,
        'subject_id' => $category->getKey(),
    ]);

    expect($result->refresh()->subject->is($category))->toBeTrue();
});

it('resolves a uuid-key subject', function () {
    $subject = UuidSubject::create(['name' => 'U']);
    $result = SolarisBatchResult::create([
        'batch_run_id' => resultRun()->id,
        'index' => 0,
        'subject_type' => UuidSubject::class,
        'subject_id' => $subject->getKey(),
    ]);

    expect($subject->getKey())->toHaveLength(36)
        ->and($result->refresh()->subject->is($subject))->toBeTrue();
});

it('cascades result deletion with the run', function () {
    $run = resultRun();
    SolarisBatchResult::create(['batch_run_id' => $run->id, 'index' => 0]);
    SolarisBatchResult::create(['batch_run_id' => $run->id, 'index' => 1]);

    $run->delete();

    expect(SolarisBatchResult::count())->toBe(0);
});

it('is pruned with its run by the prune command', function () {
    $old = SolarisBatchRun::create([
        'action_name' => 'x',
        'status' => BatchRunStatus::Completed,
        'finished_at' => now()->subDays(40),
    ]);
    SolarisBatchResult::create(['batch_run_id' => $old->id, 'index' => 0, 'value' => 'x']);
    $recent = SolarisBatchRun::create([
        'action_name' => 'x',
        'status' => BatchRunStatus::Completed,
        'finished_at' => now()->subDays(2),
    ]);
    SolarisBatchResult::create(['batch_run_id' => $recent->id, 'index' => 0, 'value' => 'y']);

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])->assertSuccessful();

    expect(SolarisBatchResult::pluck('batch_run_id')->all())->toBe([$recent->id]);
});

it('exposes config defaults and overrides', function () {
    expect(FilamentSolaris::config()->getBatchResultsTable())->toBe('solaris_batch_results')
        ->and(FilamentSolaris::config()->getResultsSummaryLimit())->toBe(100);

    config()->set('filament-solaris.batch_tracking.results.summary_limit', 5);
    config()->set('filament-solaris.batch_tracking.database.tables.results', 'custom_results');

    expect(FilamentSolaris::config()->getResultsSummaryLimit())->toBe(5)
        ->and(FilamentSolaris::config()->getBatchResultsTable())->toBe('custom_results');
});
