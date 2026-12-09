<?php

use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategoryPriority;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategoryStatus;
use Statikbe\FilamentSolaris\Tests\Fixtures\ValueRowHandler;

/*
 * Spec 63: a reviewer edits a staged row's proposed values by hand in the row
 * modal — inputs from the run's response schema, validated and sanitized on
 * save, kept on later refine turns.
 */

beforeEach(function () {
    Sleep::fake();
    RecordingStagedRunConfigurator::reset();
    AiGenerateActionFake::reset();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    Schema::dropIfExists('users');
    Schema::create('users', function ($table) {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
    });

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->integer('weight')->nullable();
        $table->boolean('is_active')->nullable();
        $table->string('status')->nullable();
        $table->integer('priority')->nullable();
        $table->timestamps();
    });

    editor();
});

afterEach(function () {
    AiGeneratorFake::reset();
    AiGenerateActionFake::reset();
    RecordingStagedRunConfigurator::reset();
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function editor(int $id = 1, ?string $name = 'Ann Reviewer'): User
{
    $user = User::query()->find($id) ?? new User;
    $user->id = $id;
    $user->forceFill(['name' => $name])->save();
    test()->actingAs($user);

    return $user;
}

/**
 * A category run (as user 1): row 0 ready, row 1 failed. Every SeedCategory
 * column but the slug: name (required), description (text), weight (integer),
 * is_active (boolean), status (string backed enum), priority (int backed enum).
 */
function editRun(?Closure $configure = null): SolarisBatchRun
{
    AiGenerator::fake([
        'records' => [
            ['_index' => 0, 'name' => 'Acme', 'description' => 'A company', 'weight' => 3, 'is_active' => true, 'status' => 'draft', 'priority' => 1],
        ],
        'failed' => [['identifier' => '1', 'reason' => 'no email given']],
    ]);

    $generator = AiGenerator::make()
        ->prompt('Describe the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name', 'description', 'weight', 'is_active', 'status', 'priority'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'tom willems']])->perCall(10))
        ->resultsTo(Create::records());

    $run = ($configure === null ? $generator : $configure($generator))->stageInline();

    AiGeneratorFake::reset();

    return $run;
}

/** A Handle run with a custom schema: summary (long text), score (number, required), tags (array), rating (integer enum). */
function editSchemaRun(): SolarisBatchRun
{
    AiGenerator::fake([
        'records' => [['_index' => 0, 'summary' => 'Short', 'score' => 2.5, 'tags' => ['a', 'b'], 'rating' => 2]],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->prompt('Rate.')
        ->schema(fn (JsonSchemaTypeFactory $s): array => [
            'summary' => $s->string()->max(2000),
            'score' => $s->number()->required(),
            'tags' => $s->array()->items($s->string()),
            'rating' => $s->integer()->enum([1, 2, 3]),
        ])
        ->inputRows(Rows::from([['name' => 'a']])->perCall(10))
        ->resultsTo(Handle::using(ValueRowHandler::class))
        ->stageInline();

    AiGeneratorFake::reset();

    return $run;
}

/** A run with evidence metadata: row 0's name is derived (needs attention), its description verbatim. */
function metadataEditRun(): SolarisBatchRun
{
    AiGenerator::fake([
        'records' => [
            ['_index' => 0, 'name' => ['value' => 'Acme', 'evidence' => 'derived', 'reasoning' => 'Guessed'], 'description' => ['value' => 'A company', 'evidence' => 'verbatim', 'reasoning' => 'Stated']],
        ],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->prompt('Describe.')
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->fieldMetadata(EvidenceMetadata::make(reasoning: true))
        ->inputRows(Rows::from([['name' => 'a']])->perCall(10))
        ->resultsTo(Create::records())
        ->stageInline();

    AiGeneratorFake::reset();

    return $run;
}

function editRow(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

function editReview(SolarisBatchRun $run): Testable
{
    return Livewire::test(ReviewStagedRun::class, ['runId' => $run->id]);
}

/** Edit, in the row modal's Proposed section. */
function editButton(): TestAction
{
    return TestAction::make('editRow')->schemaComponent(ReviewStagedRun::PROPOSED_SECTION);
}

/** Cancel edit, under the inputs in the Proposed section. */
function cancelEditButton(): TestAction
{
    return TestAction::make('cancelEdit')->schemaComponent(ReviewStagedRun::PROPOSED_SECTION);
}

/**
 * The names of the visible actions in the open row modal's Proposed section: [header, footer].
 *
 * @return array{0: list<string>, 1: list<string>}
 */
function proposedSectionActions(Testable $component): array
{
    $section = $component->instance()->mountedActionSchema0->getComponent(ReviewStagedRun::PROPOSED_SECTION, withHidden: true);
    $names = fn (array $actions): array => array_values(array_map(fn (Action $a): string => $a->getName(), array_filter($actions, fn (Action $a): bool => $a->isVisible())));

    return [$names($section->getHeaderActions()), $names($section->getFooterActions())];
}

/** The names of the open row modal's footer actions, in order, visible ones only. */
function rowModalFooterActions(Testable $component): array
{
    return array_values(array_map(
        fn (Action $a): string => $a->getName(),
        array_filter($component->instance()->getMountedAction()->getVisibleModalFooterActions(), fn (Action $a): bool => $a->isVisible()),
    ));
}

/** Open a row's modal (read-only). */
function openRowModal(SolarisBatchRun $run, int $position): Testable
{
    return editReview($run)->mountAction(TestAction::make('review')->table(editRow($run, $position)));
}

/** Open a row's modal and switch it into edit mode with Edit. */
function openEdit(SolarisBatchRun $run, int $position): Testable
{
    return openRowModal($run, $position)->callAction(editButton());
}

/** Save the row modal's edits: what the modal's Save changes button sends. */
function saveEdits(Testable $component, array $values): Testable
{
    if ($values !== []) {
        $component->fillForm(collect($values)->mapWithKeys(fn ($v, $k) => ['values.'.$k => $v])->all());
    }

    return $component->callMountedAction(['save' => true]);
}

// ── The form ─────────────────────────────────────────────────────

it('builds an input per schema type, prefilled from the proposed values', function () {
    $run = editRun();

    openEdit($run, 0)
        ->assertMountedActionModalSee('Save changes')
        ->assertFormFieldExists('values.name', fn (Field $f) => $f instanceof TextInput && ! $f->isNumeric() && $f->isMarkedAsRequired())
        ->assertFormFieldExists('values.description', fn (Field $f) => $f instanceof TextInput && ! $f->isMarkedAsRequired())
        ->assertFormFieldExists('values.weight', fn (Field $f) => $f instanceof TextInput && $f->isNumeric())
        ->assertFormFieldExists('values.is_active', fn (Field $f) => $f instanceof Toggle)
        ->assertFormFieldExists('values.status', fn (Field $f) => $f instanceof Select && $f->getOptions() === ['draft' => 'draft', 'published' => 'published'])
        ->assertFormFieldExists('values.priority', fn (Field $f) => $f instanceof Select && array_keys($f->getOptions()) === [1, 5])
        ->assertSchemaStateSet(['values' => ['name' => 'Acme', 'description' => 'A company', 'weight' => 3, 'is_active' => true, 'status' => 'draft', 'priority' => 1]]);
});

it('uses a textarea for long text, and shows arrays read-only', function () {
    $run = editSchemaRun();

    openEdit($run, 0)
        ->assertFormFieldExists('values.summary', fn (Field $f) => $f instanceof Textarea)
        ->assertFormFieldExists('values.score', fn (Field $f) => $f instanceof TextInput && $f->isNumeric() && $f->isMarkedAsRequired())
        ->assertFormFieldExists('values.rating', fn (Field $f) => $f instanceof Select && array_keys($f->getOptions()) === [1, 2, 3])
        ->assertFormFieldExists('values.tags', fn (Field $f) => $f->isDisabled())
        ->assertSchemaStateSet(['values' => ['summary' => 'Short', 'score' => 2.5, 'tags' => '["a","b"]', 'rating' => 2]]);
});

it('uses a textarea for a value that is long or spans lines', function () {
    $run = editRun();
    editRow($run, 0)->forceFill(['proposed' => [...editRow($run, 0)->proposed, 'description' => "Line one\nLine two"]])->save();

    openEdit($run, 0)->assertFormFieldExists('values.description', fn (Field $f) => $f instanceof Textarea);
});

it('shows a proposed value the schema does not describe read-only', function () {
    $run = editRun();
    editRow($run, 0)->forceFill(['proposed' => [...editRow($run, 0)->proposed, 'legacy' => 'x']])->save();

    openEdit($run, 0)->assertFormFieldExists('values.legacy', fn (Field $f) => $f->isDisabled());
});

it('prefills nothing for a failed row', function () {
    $run = editRun();

    openEdit($run, 1)->assertSchemaStateSet(['values.name' => null, 'values.description' => null, 'values.weight' => null, 'values.is_active' => false, 'values.status' => null]);
});

// ── Edit mode ────────────────────────────────────────────────────

it('opens a row read-only: the proposed values with their badges, no inputs', function () {
    $run = editRun();

    openRowModal($run, 0)
        ->assertFormFieldDoesNotExist('values.name')
        ->assertMountedActionModalSeeHtml('A company</dd>')
        ->assertMountedActionModalSee(['Edit', 'Add comment'])
        ->assertMountedActionModalDontSee(['Save changes', 'Cancel edit']);
});

it('opens a failed row read-only too: Edit is how it is fixed', function () {
    $run = editRun();

    openRowModal($run, 1)
        ->assertFormFieldDoesNotExist('values.name')
        ->assertActionVisible(editButton());
});

it('shows the inputs in place of the proposed values on Edit', function () {
    $run = editRun();

    openEdit($run, 0)
        ->assertFormFieldExists('values.name')
        ->assertMountedActionModalDontSeeHtml('A company</dd>')
        ->assertMountedActionModalSee(['Save changes', 'Add comment'])
        ->assertActionVisible(cancelEditButton());
});

it('discards the unsaved input on Cancel and goes back to the read-only view', function () {
    $run = editRun();

    $component = openEdit($run, 0)
        ->fillForm(['values.name' => 'Typed'])
        ->callAction(cancelEditButton())
        ->assertFormFieldDoesNotExist('values.name')
        ->assertActionVisible(editButton())
        ->assertMountedActionModalDontSee('Typed');

    expect(editRow($run, 0)->proposed['name'])->toBe('Acme');

    $component->callAction(editButton())->assertSchemaStateSet(['values.name' => 'Acme']);
});

it('goes back to the read-only view with the Edited badge after Save changes', function () {
    $run = editRun();

    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp'])
        ->assertFormFieldDoesNotExist('values.name')
        ->assertMountedActionModalSeeHtml('Acme Corp</dd>')
        ->assertMountedActionModalSee('Edited')
        ->assertActionVisible(editButton());
});

it('opens the next row read-only', function () {
    $run = editRun();

    openEdit($run, 0)
        ->callAction(TestAction::make('nextRow'))
        ->assertActionMounted(TestAction::make('review')->table(editRow($run, 1)))
        ->assertFormFieldDoesNotExist('values.name')
        ->assertActionVisible(editButton());
});

it('hides the History section of a row without history, and shows it with an entry', function () {
    $run = editRun();

    openRowModal($run, 0)->assertMountedActionModalDontSee('History');

    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp']);

    openRowModal($run, 0)->assertMountedActionModalSee(['History', 'Edited by Ann Reviewer']);
});

it('puts Edit in the Proposed section\'s header, and Save changes / Cancel edit under the inputs, none in the footer', function () {
    $run = editRun();

    $component = openRowModal($run, 0);

    expect(proposedSectionActions($component))->toBe([['editRow'], []])
        ->and(rowModalFooterActions($component))->not->toContain('editRow');

    $component->callAction(editButton());

    expect(proposedSectionActions($component))->toBe([[], ['saveRow', 'cancelEdit']])
        ->and(rowModalFooterActions($component))->not->toContain('saveRow')
        ->and(rowModalFooterActions($component))->not->toContain('cancelEdit');
});

it('has no footer Cancel, keeps the close ✕, and puts Previous / Next on the right', function () {
    $run = editRun();

    $component = openRowModal($run, 0);
    $review = $component->instance()->getMountedAction();

    expect($review->hasModalCloseButton())->toBeTrue()
        ->and(rowModalFooterActions($component))->toBe(['submit', 'excludeInModal', 'previousRow', 'nextRow']);

    $footer = collect($review->getVisibleModalFooterActions())->keyBy(fn (Action $a): string => $a->getName());

    expect($footer['previousRow']->getExtraAttributes())->toBe(['style' => 'margin-inline-start: auto'])
        ->and($footer['nextRow']->getExtraAttributes())->toBe([]);
});

// ── Saving ───────────────────────────────────────────────────────

it('stores only the changed fields, marks them edited and keeps the modal open', function () {
    $run = editRun();
    $row = editRow($run, 0);

    $component = saveEdits(openEdit($run, 0), ['name' => 'Acme Corp', 'weight' => '7', 'priority' => '5', 'is_active' => false])
        ->assertHasNoFormErrors()
        ->assertActionMounted(TestAction::make('review')->table($row))
        ->assertNotified((string) filament_solaris_trans('review.notifications.edit_saved'));

    $row->refresh();

    expect($row->proposed)->toBe(['name' => 'Acme Corp', 'description' => 'A company', 'weight' => 7, 'is_active' => false, 'status' => 'draft', 'priority' => 5])
        ->and($row->edited_fields)->toBe(['name', 'weight', 'is_active', 'priority'])
        ->and($row->status)->toBe(StagedRecordStatus::Ready);

    $component->assertMountedActionModalSee('Acme Corp');
});

it('stores nothing when nothing changed', function () {
    $run = editRun();
    $row = editRow($run, 0);
    $before = $row->updated_at;
    $this->travel(5)->minutes();

    saveEdits(openEdit($run, 0), [])
        ->assertHasNoFormErrors()
        ->assertNotified((string) filament_solaris_trans('review.notifications.edit_unchanged'));

    $row->refresh();

    expect($row->edited_fields)->toBeNull()
        ->and($row->comments)->toBe([])
        ->and($row->edits)->toBe([])
        ->and($row->updated_at->equalTo($before))->toBeTrue();
});

it('keeps the row\'s draft comment and the typed comment', function () {
    $run = editRun();
    editRow($run, 0)->addDraftComment('Shorter');

    $component = openEdit($run, 0)->fillForm(['comment' => 'typed']);
    saveEdits($component, ['name' => 'Acme Corp'])->assertSchemaStateSet(['comment' => 'typed']);

    expect(editRow($run, 0)->draft_comment)->toBe('Shorter');
});

it('validates required fields, types and enum values', function () {
    $run = editRun();

    saveEdits(openEdit($run, 0), ['name' => '', 'weight' => 'heavy', 'status' => 'archived', 'priority' => '3'])
        ->assertHasFormErrors(['values.name' => 'required', 'values.weight' => 'numeric', 'values.status' => 'in', 'values.priority' => 'in']);

    expect(editRow($run, 0)->proposed['name'])->toBe('Acme')
        ->and(editRow($run, 0)->edited_fields)->toBeNull();
});

it('validates an integer and a number', function () {
    $run = editRun();
    saveEdits(openEdit($run, 0), ['weight' => '2.5'])->assertHasFormErrors(['values.weight' => 'integer']);

    $schemaRun = editSchemaRun();
    saveEdits(openEdit($schemaRun, 0), ['score' => '4.75'])->assertHasNoFormErrors();

    expect(editRow($schemaRun, 0)->proposed['score'])->toBe(4.75);
});

it('does not validate the edits when only a comment is added', function () {
    $run = editRun();

    openEdit($run, 0)
        ->fillForm(['values.name' => '', 'comment' => 'Fix the name'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(editRow($run, 0)->draft_comment)->toBe('Fix the name')
        ->and(editRow($run, 0)->proposed['name'])->toBe('Acme');
});

it('runs the run\'s sanitizers on the edited values before storing them', function () {
    $run = editRun(fn (AiGenerator $g) => $g->sanitizeField('description', new StripTagsSanitizer));

    saveEdits(openEdit($run, 0), ['description' => '<script>x</script><b>Bold</b> co'])->assertHasNoFormErrors();

    expect(editRow($run, 0)->proposed['description'])->toBe('xBold co');
});

it('does not count a value the sanitizer turns back into the stored one as a change', function () {
    $run = editRun(fn (AiGenerator $g) => $g->sanitizeField('description', new StripTagsSanitizer));

    saveEdits(openEdit($run, 0), ['description' => '<b>A company</b>']);

    expect(editRow($run, 0)->edited_fields)->toBeNull();
});

it('runs closure sanitizers its configurator restores on the review page', function () {
    // With a configurator, its canReview() decides who reviews — the stager included.
    RecordingStagedRunConfigurator::$reviewers = ['1'];
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $g) => $g->sanitizeField('name', fn (string $v): string => str_replace('!', '', $v));

    $run = editRun(fn (AiGenerator $g) => $g->sanitizeField('name', fn (string $v): string => str_replace('!', '', $v))->reviewUsing(RecordingStagedRunConfigurator::class));

    saveEdits(openEdit($run, 0), ['name' => 'Acme corp!'])->assertHasNoFormErrors();

    expect(editRow($run, 0)->proposed['name'])->toBe('Acme corp');
});

it('shows the values read-only when the run\'s closure sanitizers cannot be restored', function () {
    $run = editRun(fn (AiGenerator $g) => $g->sanitizeField('name', fn (string $v): string => str_replace('!', '', $v)));

    openRowModal($run, 0)
        ->assertMountedActionModalDontSee(['Edit', 'Save changes']);

    // A forged save outside edit mode stores nothing.
    saveEdits(openRowModal($run, 0), []);

    expect(editRow($run, 0)->proposed['name'])->toBe('Acme');
});

// ── Failed rows ──────────────────────────────────────────────────

it('makes a failed row ready when the edit supplies every required value, moving its reason to the history', function () {
    $run = editRun();

    saveEdits(openEdit($run, 1), ['name' => 'Tom Willems'])->assertHasNoFormErrors();

    $row = editRow($run, 1);
    $entry = $row->edits[0];

    expect($row->status)->toBe(StagedRecordStatus::Ready)
        ->and($row->reason)->toBeNull()
        ->and($row->is_error)->toBeFalse()
        ->and($row->proposed)->toBe(['name' => 'Tom Willems'])
        ->and($row->edited_fields)->toBe(['name'])
        ->and($row->comments)->toBe([])
        ->and($entry['fixed'])->toBeTrue()
        ->and($entry['reason'])->toBe('no email given');
});

it('keeps a failed row failed when the edit misses a required value', function () {
    $run = editRun();

    saveEdits(openEdit($run, 1), ['description' => 'A person'])->assertHasNoFormErrors();

    $row = editRow($run, 1);

    expect($row->status)->toBe(StagedRecordStatus::Failed)
        ->and($row->reason)->toBe('no email given')
        ->and($row->proposed)->toBe(['description' => 'A person'])
        ->and($row->edits[0])->not->toHaveKey('fixed');
});

it('approves the edited values as stored', function () {
    $run = editRun();

    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp']);
    saveEdits(openEdit($run, 1), ['name' => 'Tom Willems', 'status' => 'published', 'priority' => '5']);

    AiGenerator::fromStagedRun($run)->commit($run);

    expect(SeedCategory::query()->orderBy('id')->get(['name', 'status', 'priority'])->map(fn ($c) => [$c->name, $c->status, $c->priority])->all())
        ->toBe([['Acme Corp', SeedCategoryStatus::Draft, SeedCategoryPriority::Low], ['Tom Willems', SeedCategoryStatus::Published, SeedCategoryPriority::High]]);
});

// ── History, badge, metadata ─────────────────────────────────────

it('adds a history entry with who, when and per changed field the old and the new value', function () {
    $run = editRun();
    $this->travelTo(now()->setDate(2026, 12, 9)->setTime(10, 30));

    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp', 'weight' => '7'])
        ->assertMountedActionModalSee(['Edited by Ann Reviewer', 'Name', 'Acme', 'Acme Corp']);

    expect(editRow($run, 0)->comments)->toBe([])
        ->and(editRow($run, 0)->edits)->toBe([[
            'user_id' => 1,
            'user_name' => 'Ann Reviewer',
            'edited_at' => now()->toIso8601String(),
            'changes' => ['name' => ['Acme', 'Acme Corp'], 'weight' => [3, 7]],
        ]]);
});

it('does not count a row with only edits in its history as commented', function () {
    $run = editRun();

    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp']);

    $component = editReview($run);

    expect($component->instance()->counts()['commented'])->toBe(0);
    $component->set('activeTab', 'commented')->assertCanNotSeeTableRecords([editRow($run, 0)]);

    editRow($run, 0)->forceFill(['comments' => [...editRow($run, 0)->comments, ['text' => 'x', 'sent_at' => now()->toIso8601String(), 'turn' => 1, 'outcome' => 'updated', 'changed' => []]]])->save();

    expect(editReview($run)->instance()->counts()['commented'])->toBe(1);
});

it('shows comments and edits in one history, in time order', function () {
    $run = editRun();
    $row = editRow($run, 0);
    $row->forceFill(['comments' => [['text' => 'Shorter please', 'sent_at' => '2026-12-09T09:00:00+00:00', 'turn' => 1, 'outcome' => 'updated', 'changed' => []]]])->save();
    $this->travelTo(Carbon::parse('2026-12-09T10:00:00+00:00'));

    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp']);
    $this->travelTo(Carbon::parse('2026-12-09T11:00:00+00:00'));
    editRow($run, 0)->forceFill(['comments' => [...editRow($run, 0)->comments, ['text' => 'Now the email', 'sent_at' => '2026-12-09T11:00:00+00:00', 'turn' => 2, 'outcome' => 'updated', 'changed' => []]]])->save();

    expect(array_map(
        fn (array $entry): string => $entry['text'] ?? 'edit',
        editRow($run, 0)->history(),
    ))->toBe(['Shorter please', 'edit', 'Now the email']);

    editReview($run)
        ->mountTableAction('review', editRow($run, 0))
        ->assertSeeInOrder(['Shorter please', 'Edited by Ann Reviewer', 'Now the email']);
});

it('shows an Edited badge for an edited value, clears its metadata and takes the row off Needs attention', function () {
    $run = metadataEditRun();

    expect(editReview($run)->instance()->tabs()['needs_attention']['count'])->toBe(1);

    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp']);

    $row = editRow($run, 0);
    $component = editReview($run);

    expect($row->metadata)->toBe(['description' => ['evidence' => 'verbatim', 'reasoning' => 'Stated']])
        ->and($component->instance()->tabs()['needs_attention']['count'])->toBe(0)
        ->and($component->instance()->metadataBadge($row, 'name')?->toHtml())->toContain('Edited')
        ->and($component->instance()->metadataBadge($row, 'description')?->toHtml())->toContain('Verbatim');

    $component->assertSee('Edited');
});

it('ignores an edited field\'s metadata on the Needs attention tab', function () {
    $run = metadataEditRun();
    // Metadata an edit left behind (e.g. from before the edit cleared it) does not count.
    editRow($run, 0)->forceFill(['edited_fields' => ['name']])->save();

    expect(editReview($run)->instance()->tabs()['needs_attention']['count'])->toBe(0);
});

// ── Access ───────────────────────────────────────────────────────

it('refuses to save once the run left review', function () {
    $run = editRun();
    $component = openEdit($run, 0);

    $run->forceFill(['status' => BatchRunStatus::Discarded])->save();

    saveEdits($component, ['name' => 'Acme Corp']);

    expect(editRow($run, 0)->proposed['name'])->toBe('Acme');
});

it('offers no editing on a closed run', function () {
    $run = editRun();
    $run->forceFill(['status' => BatchRunStatus::Completed])->save();

    openRowModal($run, 0)
        ->assertMountedActionModalSee('Acme')
        ->assertMountedActionModalDontSee(['Edit', 'Save changes']);
});

it('lets a colleague the configurator allows edit, and refuses other users', function () {
    $run = editRun(fn (AiGenerator $g) => $g->reviewUsing(RecordingStagedRunConfigurator::class));
    RecordingStagedRunConfigurator::$reviewers = ['2'];

    editor(2, 'Bob Colleague');
    saveEdits(openEdit($run, 0), ['name' => 'Acme Corp']);

    expect(editRow($run, 0)->edits[0]['user_name'])->toBe('Bob Colleague');

    editor(3, 'Eve');
    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertForbidden();
});

// ── The overlay ──────────────────────────────────────────────────

it('edits a row of a run staged in the action\'s overlay', function () {
    AiGenerateAction::fakeEach([[
        'records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A company'], ['_index' => 1, 'name' => 'Bolt', 'description' => 'Screws']],
        'failed' => [],
    ]]);

    $page = Livewire::test(ReviewGenerateComponent::class)->callAction('reviewImport', ['tone' => 'formal']);
    $run = SolarisBatchRun::sole();

    saveEdits(openEdit($run, 1), ['description' => 'Bolts and screws'])->assertHasNoFormErrors();

    expect(editRow($run, 1)->proposed)->toBe(['name' => 'Bolt', 'description' => 'Bolts and screws']);

    $page->callMountedAction(['reviewRunId' => $run->id, 'reviewOperation' => 'commit', 'reviewMessage' => null]);

    expect(SeedCategory::query()->orderBy('id')->pluck('description')->all())->toBe(['A company', 'Bolts and screws']);
});

it('stores a required toggle left off when it completes a failed row, and leaves it out otherwise', function () {
    AiGenerator::fake(['records' => [], 'failed' => [['identifier' => '0', 'reason' => 'unknown']]]);

    $run = AiGenerator::make()
        ->prompt('Flag.')
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['title' => $s->string()->required(), 'flag' => $s->boolean()->required(), 'note' => $s->string()])
        ->inputRows(Rows::from([['name' => 'a']])->perCall(10))
        ->resultsTo(Handle::using(ValueRowHandler::class))
        ->stageInline();
    AiGeneratorFake::reset();

    saveEdits(openEdit($run, 0), ['note' => 'n']);

    expect(editRow($run, 0)->proposed)->toBe(['note' => 'n'])
        ->and(editRow($run, 0)->status)->toBe(StagedRecordStatus::Failed);

    saveEdits(openEdit($run, 0), ['title' => 'T']);

    expect(editRow($run, 0)->proposed)->toBe(['note' => 'n', 'title' => 'T', 'flag' => false])
        ->and(editRow($run, 0)->status)->toBe(StagedRecordStatus::Ready)
        ->and(editRow($run, 0)->edited_fields)->toBe(['note', 'title', 'flag']);
});

it('fixes an excluded failed row: its reason goes, it stays excluded and includes as Ready', function () {
    $run = editRun();
    editRow($run, 1)->exclude();

    saveEdits(openEdit($run, 1), ['name' => 'Tom Willems']);

    $row = editRow($run, 1);

    expect($row->status)->toBe(StagedRecordStatus::Excluded)
        ->and($row->reason)->toBeNull();

    $row->include();

    expect($row->fresh()->status)->toBe(StagedRecordStatus::Ready);
});
