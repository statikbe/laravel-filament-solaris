<?php

use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewHostComponent;

/*
 * Spec 61 part B: the review shows each field's metadata — a badge in the
 * table, every key in the row modal — and a Needs attention tab.
 */

beforeEach(function () {
    Sleep::fake();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('users');
    Schema::create('users', function ($table) {
        $table->id();
        $table->timestamps();
    });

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
    $user->save();
    test()->actingAs($user);
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** @return array{value: mixed, evidence: string, reasoning: string} */
function evr(mixed $value, string $evidence, string $reasoning): array
{
    return ['value' => $value, 'evidence' => $evidence, 'reasoning' => $reasoning];
}

/**
 * Stage four rows with evidence metadata: A all verbatim, B a derived
 * description, C a derived name, D failed.
 */
function stageMetadataRun(): SolarisBatchRun
{
    AiGenerator::fake([
        'records' => [
            ['_index' => 0, 'name' => evr('Acme', 'verbatim', 'Named in the row'), 'description' => evr('A company', 'verbatim', 'Stated')],
            ['_index' => 1, 'name' => evr('Bolt', 'verbatim', 'Named in the row'), 'description' => evr('Screws', 'derived', 'Guessed from the name')],
            ['_index' => 2, 'name' => evr('Crane', 'derived', 'Rebuilt from a typo'), 'description' => evr('Lifts', 'verbatim', 'Stated')],
        ],
        'failed' => [['identifier' => '3', 'reason' => 'not a category']],
    ]);

    $run = ReviewHostComponent::generator()->fieldMetadata(EvidenceMetadata::make(reasoning: true))->stageInline();

    AiGeneratorFake::reset();

    return $run;
}

function metadataRow(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

function metadataReview(SolarisBatchRun $run): Testable
{
    return Livewire::test(ReviewStagedRun::class, ['runId' => $run->id]);
}

it('shows a badge beside each proposed value, with the reasoning as its tooltip', function () {
    $run = stageMetadataRun();

    metadataReview($run)
        ->assertSee(['Verbatim', 'Derived'])
        ->assertSeeHtml('title="Guessed from the name"')
        ->assertSeeHtml('title="Rebuilt from a typo"');
});

it('shows every metadata key with a badge per field in the row modal', function () {
    $run = stageMetadataRun();

    metadataReview($run)
        ->mountAction(TestAction::make('review')->table(metadataRow($run, 1)))
        ->assertMountedActionModalSee(['Derived', 'Evidence', 'Reasoning', 'Guessed from the name', 'Named in the row']);
});

it('adds a Needs attention tab after Ready with the rows that have a field to look at', function () {
    $run = stageMetadataRun();
    [$a, $b, $c, $d] = [metadataRow($run, 0), metadataRow($run, 1), metadataRow($run, 2), metadataRow($run, 3)];

    $component = metadataReview($run);

    expect(array_keys($component->instance()->tabs()))->toBe(['all', 'ready', 'needs_attention', 'failed', 'commented', 'excluded'])
        ->and($component->instance()->tabs()['needs_attention'])->toBe(['icon' => 'heroicon-o-exclamation-triangle', 'color' => 'warning', 'count' => 2]);

    $component->assertSee('Needs attention')
        ->set('activeTab', 'needs_attention')
        ->assertCanSeeTableRecords([$b, $c])
        ->assertCanNotSeeTableRecords([$a, $d]);
});

it('leaves excluded rows off the Needs attention tab', function () {
    $run = stageMetadataRun();
    metadataRow($run, 1)->exclude();

    $component = metadataReview($run);

    expect($component->instance()->tabs()['needs_attention']['count'])->toBe(1);
    $component->set('activeTab', 'needs_attention')
        ->assertCanSeeTableRecords([metadataRow($run, 2)])
        ->assertCanNotSeeTableRecords([metadataRow($run, 1)]);
});

it('steps through the Needs attention tab with previous / next', function () {
    $run = stageMetadataRun();
    [$b, $c] = [metadataRow($run, 1), metadataRow($run, 2)];

    metadataReview($run)
        ->set('activeTab', 'needs_attention')
        ->mountAction(TestAction::make('review')->table($b))
        ->assertMountedActionModalSee('Row 2 · 1 of 2')
        ->callAction(TestAction::make('nextRow'))
        ->assertActionMounted(TestAction::make('review')->table($c));
});

it('shows no Needs attention tab and no badges without metadata', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A company']], 'failed' => []]);
    $run = ReviewHostComponent::generator()->stageInline();

    $component = metadataReview($run);

    expect(array_keys($component->instance()->tabs()))->toBe(['all', 'ready', 'failed', 'commented', 'excluded']);
    $component->assertDontSee(['Needs attention', 'Verbatim']);
});
