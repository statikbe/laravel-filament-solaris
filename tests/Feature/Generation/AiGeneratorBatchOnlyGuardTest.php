<?php

use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

function guardTestGenerator(): AiGenerator
{
    return AiGenerator::make()->prompt('P')->schema(fn ($s) => ['t' => $s->string()]);
}

it('throws for each batch-only setter on a single call', function (Closure $configure, string $setter) {
    SolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => $configure(guardTestGenerator())->runInline())
        ->toThrow(InvalidArgumentException::class, "->{$setter}()");
})->with([
    'sourceRecords' => [fn ($g) => $g->sourceRecords([]), 'sourceRecords'],
    'count' => [fn ($g) => $g->count(3), 'count'],
    'batchSize' => [fn ($g) => $g->batchSize(5), 'batchSize'],
    'promptContextColumns' => [fn ($g) => $g->promptContextColumns(['a']), 'promptContextColumns'],
    'userInput' => [fn ($g) => $g->userInput(['a' => 1]), 'userInput'],
    'trackBatchRuns' => [fn ($g) => $g->trackBatchRuns(), 'trackBatchRuns'],
    'onCompletion' => [fn ($g) => $g->onCompletion([]), 'onCompletion'],
    'withFailureReport' => [fn ($g) => $g->withFailureReport(), 'withFailureReport'],
]);

it('uses the verbatim message for one setter', function () {
    SolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => guardTestGenerator()->batchSize(5)->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->batchSize() only applies with a write terminal (->createRecords() / ->updateRecords()); it is ignored on a single call.');
});

it('names every offending setter in one verbatim message', function () {
    SolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => guardTestGenerator()->count(3)->batchSize(5)->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->count(), ->batchSize() only apply with a write terminal (->createRecords() / ->updateRecords()); they are ignored on a single call.');
});

it('throws the guard on a conversational single call without calling the AI', function () {
    ConversationalSolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => guardTestGenerator()->conversational()->count(2)->runInline())
        ->toThrow(InvalidArgumentException::class, '->count() only applies with a write terminal');
});

it('trips on a setter called with its default value', function () {
    SolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => guardTestGenerator()->count(1)->runInline())
        ->toThrow(InvalidArgumentException::class, '->count()')
        ->and(fn () => guardTestGenerator()->batchSize(10)->runInline())
        ->toThrow(InvalidArgumentException::class, '->batchSize()');
});

it('does not trip on a plain single call', function () {
    SolarisAgent::fake([['t' => 'x']]);

    expect(guardTestGenerator()->runInline())->toBeInstanceOf(GenerationResult::class);
});

it('does not trip with a write terminal', function () {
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

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->createRecords()
        ->count(2)
        ->batchSize(1)
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'A']],
            'failed' => [],
        ]))
        ->runInline();

    Schema::dropIfExists('seed_categories');

    expect($summary)->toBeInstanceOf(BatchSummary::class);
});

it('does not trip when a batch feature is switched off', function () {
    SolarisAgent::fake([['t' => 'x']]);

    $result = guardTestGenerator()->trackBatchRuns(false)->withFailureReport(false)->runInline();

    expect($result->data)->toBe(['t' => 'x']);
});
