<?php

use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Livewire\ReviewRunProblems;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\UserInput;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RunDataGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 71: ->fieldLabels() replaces the headings the review makes from field
 * names. Display only: the AI, the stored rows and the report keep the names.
 */

beforeEach(function () {
    AiGenerateActionFake::reset();
    RunDataGenerateComponent::$makeAction = null;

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

    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));

    $this->actingAs((new User)->forceFill(['id' => 1]));
});

afterEach(function () {
    AiGenerateActionFake::reset();
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** @param  array<string, string>|null  $labels */
function labelledRun(?array $labels): SolarisBatchRun
{
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A company']], 'failed' => []]);

    $generator = AiGenerator::make()->prompt('Describe.')->forModel(SeedCategory::class)->only(['name', 'description'])
        ->inputRows(Rows::from([['name' => 'a', 'colour' => 'red']]))
        ->resultsTo(Create::records());

    return ($labels === null ? $generator : $generator->fieldLabels($labels))->stageInline();
}

it('shows the labels in the table, the row window, its source row and the edit form', function () {
    $run = labelledRun(['name' => 'Bedrijf', 'description' => 'Omschrijving', 'colour' => 'Kleur']);

    $review = Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])
        ->assertSee(['Bedrijf', 'Omschrijving'])
        ->assertDontSee(['Name', 'Description'])
        ->mountTableAction('review', $run->stagedRecords()->sole())
        ->assertMountedActionModalSee(['Bedrijf', 'Omschrijving', 'Kleur'])
        ->assertMountedActionModalDontSee(['Name', 'Description', 'Colour']);

    $review->callAction(TestAction::make('editRow')->schemaComponent(ReviewStagedRun::PROPOSED_SECTION))
        ->assertMountedActionModalSee(['Bedrijf', 'Omschrijving'])
        ->assertMountedActionModalDontSee(['Name', 'Description']);
});

it('shows the labels in the history: changed by the AI and by hand', function () {
    $run = labelledRun(['name' => 'Bedrijf']);
    $row = $run->stagedRecords()->sole();
    $row->update([
        'comments' => [['text' => 'Shorter', 'turn' => 1, 'outcome' => 'updated', 'changed' => ['name', 'description']]],
        'edits' => [['kind' => 'edit', 'user_name' => 'Ann', 'edited_at' => now()->toISOString(), 'changes' => ['name' => ['a', 'b']]]],
    ]);

    $html = view('filament-solaris::review.row', ['part' => 'history', 'record' => $row, 'run' => $run, 'columns' => []])->render();

    expect($html)->toContain('Bedrijf, Description')->toContain('Bedrijf:')->not->toContain('Name');
});

it('shows the labels in the input of a problem', function () {
    $run = labelledRun(['name' => 'Bedrijf']);
    $problem = $run->problems()->create(['type' => 'failure', 'reason' => 'no', 'input' => ['name' => 'a', 'colour' => 'red']]);

    Livewire::test(ReviewRunProblems::class, ['runId' => $run->id])
        ->mountTableAction('view', $problem)
        ->assertMountedActionModalSee(['Bedrijf', 'Colour'])
        ->assertMountedActionModalDontSee('Name');
});

it('keeps the heading of a field without a label and ignores labels it has no use for', function (?array $labels) {
    $run = labelledRun($labels);

    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertSee(['Name', 'Description']);

    expect($run->fieldLabel('name'))->toBe('Name')->and($run->fieldLabel('due_on'))->toBe('Due On');
})->with([
    'none' => [null],
    'an unknown field' => [['nope' => 'Nee']],
    'a blank label' => [['name' => ' ']],
]);

it('stores nothing without labels', function () {
    expect(labelledRun(null)->meta['staging'])->not->toHaveKey('labels');
});

it('escapes a label', function () {
    $run = labelledRun(['name' => '<script>alert(1)</script>']);

    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->mountTableAction('review', $run->stagedRecords()->sole())
        ->assertMountedActionModalDontSeeHtml('<script>alert(1)</script>');
});

it('keeps the labels away from the AI and works with a custom schema', function (string $method) {
    AiGenerator::fake(['records' => [['text' => 'blauw']], 'failed' => []]);

    $run = AiGenerator::make()->prompt('Read.')
        ->schema(fn (JsonSchemaTypeFactory $schema): array => ['text' => $schema->string()->required()])
        ->inputRows(Rows::extract())
        ->resultsTo(Handle::bulk(RecordingChunkHandler::class))
        ->fieldLabels(['text' => 'Dicteewoord'])
        ->{$method}()->refresh();

    expect($run->fieldLabel('text'))->toBe('Dicteewoord');
    AiGenerator::assertPrompted(fn ($prompt): bool => ! str_contains($prompt->prompt.json_encode($prompt->agent->schema(new JsonSchemaTypeFactory)), 'Dicteewoord'));
})->with(['stageInline', 'stageQueued']);

it('takes labels on the action, also from a closure with the user input', function (bool $closure) {
    SeedCategory::create(['name' => 'Parent']);
    AiGenerateAction::fake(['records' => [['name' => 'Acme']], 'failed' => []]);
    RunDataGenerateComponent::$makeAction = fn (): AiGenerateAction => AiGenerateAction::make('import')
        ->userInput(UserInput::make()->fields([TextInput::make('word')]))
        ->forModel(SeedCategory::class)->only(['name'])
        ->prompt('Make.')->count(1)->createRecords()->withPreview()
        ->fieldLabels($closure
            ? fn (SeedCategory $record, array $userInput): array => ['name' => $record->name.' '.$userInput['word']]
            : ['name' => 'Parent Naam']);

    Livewire::test(RunDataGenerateComponent::class)
        ->callAction(TestAction::make('import')->table(SeedCategory::sole()), ['word' => 'Naam']);

    expect(SolarisBatchRun::sole()->fieldLabel('name'))->toBe('Parent Naam');
})->with(['closure' => true, 'array' => false]);
