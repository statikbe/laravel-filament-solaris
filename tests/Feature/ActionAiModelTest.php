<?php

use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Actions\DictationToolbarAction;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordPageGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RunDataGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * The AI model of ->provider($provider, $model) is not Filament's ->model(), the
 * Eloquent class of the action's record: mixed up, an action with an AI model
 * has no $record.
 */

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingAfterWritten::reset();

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

    $user = new User;
    $user->id = 1;
    test()->actingAs($user);
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingAfterWritten::reset();
    RecordPageGenerateComponent::$makeAction = null;
    RunDataGenerateComponent::$makeAction = null;
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** An action whose closures all need the record they are called on. */
function amAction(string|Closure $model): AiGenerateAction
{
    return AiGenerateAction::make('import')
        ->provider('anthropic', $model)
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->visible(fn (?SeedCategory $record): bool => $record !== null)
        ->prompt(fn (SeedCategory $record): string => "Children of {$record->name}.")
        ->createRecords()
        ->afterWritten(RecordingAfterWritten::class)
        ->runData(fn (SeedCategory $record): array => ['list_id' => $record->id])
        ->fixedAttributes(fn (SeedCategory $record): array => ['slug' => $record->slug]);
}

/** Call the action in a table row or in the header of the record's own page. */
function amCall(string $place, Closure $make, SeedCategory $record): Testable
{
    if ($place === 'table') {
        RunDataGenerateComponent::$makeAction = $make;

        return Livewire::test(RunDataGenerateComponent::class)
            ->callAction(TestAction::make('import')->table($record));
    }

    RecordPageGenerateComponent::$makeAction = $make;

    return Livewire::test(RecordPageGenerateComponent::class, ['record' => $record])->callAction('header');
}

it('keeps the record of an action with an AI model', function (string $place, bool $closure) {
    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Child']], 'failed' => []]]);
    $list = SeedCategory::query()->create(['name' => 'List', 'slug' => 'first']);

    amCall($place, fn () => amAction($closure ? fn (): string => 'claude-test' : 'claude-test'), $list);

    expect(SeedCategory::query()->where('name', 'Child')->sole()->slug)->toBe('first')
        ->and(RecordingAfterWritten::$received[0]->runData)->toBe(['list_id' => $list->id]);
    AiGenerateAction::assertPrompted(fn ($prompt): bool => $prompt->model === 'claude-test'
        && str_contains($prompt->prompt, 'Children of List.'));
})->with(['table', 'header'])->with(['string model' => false, 'closure model' => true]);

it('does not send the Eloquent model of ->model() to the AI', function () {
    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Child']], 'failed' => []]]);
    $list = SeedCategory::query()->create(['name' => 'List', 'slug' => 'first']);

    amCall('table', fn () => amAction('claude-test')->model(SeedCategory::class), $list);

    AiGenerateAction::assertPrompted(fn ($prompt): bool => $prompt->model === 'claude-test');
    expect(amAction('claude-test')->model(SeedCategory::class)->getModel())->toBe(SeedCategory::class)
        ->and(amAction('claude-test')->getCustomModel())->toBeNull();
});

it('binds the review of an action with an AI model to its record', function (string $place) {
    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Child']], 'failed' => []]]);
    $list = SeedCategory::query()->create(['name' => 'List', 'slug' => 'first']);

    amCall($place, fn () => amAction('claude-test')->withPreview(), $list);

    expect(SolarisBatchRun::sole()->meta['review_record'])->toBe('record:'.$list->getMorphClass().'|'.$list->id);
})->with(['table', 'header']);

it('declares no property that Filament\'s Action already has', function (string $class) {
    $own = [];

    for ($level = new ReflectionClass($class); $level->getName() !== Action::class; $level = $level->getParentClass()) {
        foreach ($level->getProperties() as $property) {
            if ($property->getDeclaringClass()->getName() === $level->getName()) {
                $own[] = $property->getName();
            }
        }
    }

    expect(array_values(array_filter($own, fn (string $name): bool => property_exists(Action::class, $name))))->toBe([]);
})->with([
    AiFormAction::class,
    AiGenerateAction::class,
    ImageGenerationAction::class,
    DictationFieldAction::class,
    DictationToolbarAction::class,
]);
