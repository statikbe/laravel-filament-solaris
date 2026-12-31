<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();   // drop any table leaked by an earlier test (idempotent)
        $migration->up();
    }
});
afterEach(fn () => AiGenerateActionFake::reset());

// ── Conversational rejected at configuration (spec 57 item 13); preview allowed since spec 59 ──

it('accepts ->withPreview() and ->previewSlideOver() (spec 59 lifts the spec 57 rejection)', function () {
    $action = AiGenerateAction::make('preview')->withPreview();

    expect($action->shouldPreview())->toBeTrue()
        ->and($action->isPreviewSlideOver())->toBeFalse()
        ->and($action->previewSlideOver()->isPreviewSlideOver())->toBeTrue()
        ->and($action->previewSlideOver(false)->isPreviewSlideOver())->toBeFalse();
});

it('rejects ->conversational() at configuration', function (bool|Closure $conversational) {
    expect(fn () => AiGenerateAction::make('chat')->conversational($conversational))
        ->toThrow(InvalidArgumentException::class, 'AiGenerateAction does not support ->conversational()');
})->with([
    'true' => [true],
    'closure' => [fn () => fn (): bool => true],
]);

it('accepts the disabling forms ->withPreview(false) and ->conversational(false)', function () {
    $action = AiGenerateAction::make('plain')->withPreview(false)->conversational(false);

    expect($action->shouldPreview())->toBeFalse()
        ->and($action->isConversational())->toBeFalse();
});

// ── Generator-owned rules still reject through the action (spec 57 item 11) ──

/**
 * Every misconfiguration the action no longer checks itself, on each execute path
 * (from scratch / records loop, inline / queued, real / fake). The generator's
 * validateRun() must reject it before any AI call, run row or job.
 */
dataset('generator-owned misconfigurations', [
    'outputSchema + forModel, from scratch' => [
        fn () => AiGenerateAction::make('x')->prompt('x')
            ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['a' => $s->string()])
            ->forModel(SeedCategory::class)
            ->createRecords(),
        '->forModel() and ->schema() both define the response schema',
    ],
    'outputSchema + forModel, records loop' => [
        fn () => AiGenerateAction::make('x')->prompt('x')
            ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['a' => $s->string()])
            ->forModel(SeedCategory::class)
            ->sourceRecords([['name' => 'a']])
            ->handleUsing(fn () => null),
        '->forModel() and ->schema() both define the response schema',
    ],
    'createRecords without forModel, from scratch' => [
        fn () => AiGenerateAction::make('x')->prompt('x')
            ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['a' => $s->string()])
            ->createRecords(),
        '->resultsTo(Create::records() | Update::records()) requires ->forModel()',
    ],
    'updateRecords without forModel, records loop' => [
        fn () => AiGenerateAction::make('x')->prompt('x')
            ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['a' => $s->string()])
            ->sourceRecords([['name' => 'a']])
            ->updateRecords(),
        '->resultsTo(Create::records() | Update::records()) requires ->forModel()',
    ],
    'updateRecords without sourceRecords' => [
        fn () => AiGenerateAction::make('x')->prompt('x')
            ->forModel(SeedCategory::class)
            ->updateRecords(),
        '->resultsTo(Update::records()) needs ->inputRows(Rows::from(...)); without source rows there is nothing to update',
    ],
]);

it('rejects a generator-owned misconfiguration through the action (fake)', function (Closure $make, string $message, bool $queued) {
    Bus::fake();
    AiGenerateAction::fake(['records' => [], 'failed' => []]);

    $action = $make()->queued($queued);

    expect(fn () => $action->execute())->toThrow(InvalidArgumentException::class, $message);

    AiGenerateAction::assertNotCalled();
    expect(SolarisBatchRun::count())->toBe(0);
    Bus::assertNothingBatched();
    Bus::assertNothingDispatched();
})->with('generator-owned misconfigurations')->with(['inline' => false, 'queued' => true]);

it('rejects a generator-owned misconfiguration through the action (real path)', function (Closure $make, string $message, bool $queued) {
    Bus::fake();
    SolarisAgent::fake([['records' => [], 'failed' => []]]);

    $action = $make()->queued($queued);

    expect(fn () => $action->execute())->toThrow(InvalidArgumentException::class, $message);

    SolarisAgent::assertNeverPrompted();
    expect(SolarisBatchRun::count())->toBe(0);
    Bus::assertNothingBatched();
    Bus::assertNothingDispatched();
})->with('generator-owned misconfigurations')->with(['inline' => false, 'queued' => true]);

// ── Run data and fixed attributes (spec 70) ──────────────────────

it('needs createRecords() for fixed attributes', function (Closure $destination, bool $closure) {
    AiGenerateAction::fake(['records' => [], 'failed' => []]);
    $action = AiGenerateAction::make('x')->prompt('x')->forModel(SeedCategory::class)
        ->fixedAttributes($closure ? fn (): array => ['slug' => 'x'] : ['slug' => 'x']);

    expect(fn () => $destination($action)->execute())
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->fixedAttributes() needs ->createRecords().');

    expect(SolarisBatchRun::count())->toBe(0);
    AiGenerateAction::assertNotCalled();
})->with([
    'handler' => [fn (AiGenerateAction $action) => $action->handleUsing(fn () => null)],
    'chunk handler' => [fn (AiGenerateAction $action) => $action->sourceRecords([['name' => 'a']])->handleChunkUsing(fn () => null)],
    'updateRecords()' => [fn (AiGenerateAction $action) => $action->sourceRecords([['id' => 1]])->updateRecords()],
])->with(['array' => false, 'closure' => true]);

it('refuses run data on a custom outputSchema() single call', function (bool $closure) {
    AiGenerateAction::fake(['a' => 'b']);

    expect(fn () => AiGenerateAction::make('x')->prompt('x')
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['a' => $s->string()])
        ->handleUsing(fn () => null)
        ->runData($closure ? fn (): array => ['list_id' => 5] : ['list_id' => 5])
        ->execute())
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->runData() needs ->forModel() or ->sourceRecords()');

    AiGenerateAction::assertNotCalled();
})->with(['array' => false, 'closure' => true]);
