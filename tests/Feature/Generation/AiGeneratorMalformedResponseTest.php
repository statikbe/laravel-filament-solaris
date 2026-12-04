<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGeneratorFake::reset();
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });

    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/**
 * @return array<int, string>
 */
function malformedFailureReasons(?string $runId): array
{
    return SolarisBatchRun::findOrFail($runId)->problems()->where('type', 'failure')->pluck('reason')->all();
}

it('fails the chunk inline when the AI returns a malformed batched response', function (array $response, string $reason) {
    AiGenerator::fake($response);

    $summary = AiGenerator::make()
        ->eventSource('malformed')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->track());

    expect($summary->succeeded)->toBe(0)
        ->and($summary->failed)->toBe(2)
        ->and(SeedCategory::count())->toBe(0)
        ->and(SolarisBatchRun::findOrFail($summary->runId)->status)->toBe(BatchRunStatus::Completed)
        ->and(malformedFailureReasons($summary->runId))->toBe([$reason, $reason]);
})->with([
    'records is a string' => [
        ['records' => 'malformed'],
        'AI response error: expected `records` to be a list of objects, got string',
    ],
    'records is an int' => [
        ['records' => 42, 'failed' => []],
        'AI response error: expected `records` to be a list of objects, got int',
    ],
    'failed is a string' => [
        ['records' => [], 'failed' => 'oops'],
        'AI response error: expected `failed` to be a list of objects, got string',
    ],
    'a record is a string' => [
        ['records' => ['a', ['_index' => 1, 'name' => 'B']], 'failed' => []],
        'AI response error: expected each `records` entry to be an object, got string',
    ],
    'a record is a JSON list' => [
        ['records' => [['A', 'a'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        'AI response error: expected each `records` entry to be an object, got a JSON list',
    ],
    'a failed entry is a string' => [
        ['records' => [], 'failed' => ['row 0 broke']],
        'AI response error: expected each `failed` entry to be an object, got string',
    ],
]);

it('does not retry a malformed batched response', function () {
    Sleep::fake();
    $fake = AiGenerator::fakeEach([
        ['records' => 'malformed'],
        ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []],
    ]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->retries(3));

    expect($summary->failed)->toBe(1)->and(SeedCategory::count())->toBe(0);
    Sleep::assertNeverSlept();
    $fake->assertCalledTimes(1);
});

it('fails the from-scratch call inline on a malformed response', function () {
    AiGenerator::fake(['records' => 'malformed']);

    $summary = AiGenerator::make()
        ->eventSource('malformed')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->prompt('Generate categories')
        ->runInline(Inline::make()->track());

    expect(SeedCategory::count())->toBe(0);
})->throws(
    BatchGenerationException::class,
    'AI response error: expected `records` to be a list of objects, got string',
);

it('fails the chunk on the queued worker without crashing the job', function () {
    config()->set('queue.default', 'sync');
    AiGenerator::fakeEach([
        ['records' => 'malformed'],
        ['records' => [['_index' => 0, 'name' => 'C', 'slug' => 'c']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('malformed-queued')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->runQueued();

    $run->refresh();
    expect($run->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(1)
        ->and($run->failed)->toBe(2)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['C'])
        ->and(malformedFailureReasons($run->id))->toBe([
            'AI response error: expected `records` to be a list of objects, got string',
            'AI response error: expected `records` to be a list of objects, got string',
        ]);
});

it('fails a queued from-scratch call cleanly on a malformed response', function () {
    config()->set('queue.default', 'sync');
    AiGenerator::fake(['records' => 'malformed']);

    $run = AiGenerator::make()
        ->eventSource('malformed-queued')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->prompt('Generate categories')
        ->runQueued();

    $run->refresh();
    expect($run->status)->toBe(BatchRunStatus::Completed)
        ->and($run->failed)->toBe(1)
        ->and(SeedCategory::count())->toBe(0)
        ->and(malformedFailureReasons($run->id))->toBe([
            'AI response error: expected `records` to be a list of objects, got string',
        ]);
});
