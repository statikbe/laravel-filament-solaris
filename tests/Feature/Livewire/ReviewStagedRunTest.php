<?php

use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Support\Facades\FilamentIcon;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewHostComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
    ReviewHostComponent::$forRunOwner = false;
    ReviewHostComponent::$built = 0;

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
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function signInReviewer(int $id = 1): User
{
    $user = User::query()->find($id) ?? new User;
    $user->id = $id;
    $user->save();
    test()->actingAs($user);

    return $user;
}

/**
 * Stage four rows through the host's generator (as user 1): A and B ready,
 * C ready with a long description, D failed.
 */
function stageReviewRun(): SolarisBatchRun
{
    signInReviewer();

    AiGenerator::fake([
        'records' => [
            ['_index' => 0, 'name' => 'Acme', 'description' => 'A company'],
            ['_index' => 1, 'name' => 'Bolt', 'description' => 'Screws'],
            ['_index' => 2, 'name' => 'Crane', 'description' => str_repeat('Lifting things up high. ', 10)],
        ],
        'failed' => [['identifier' => '3', 'reason' => 'not a category']],
    ]);

    $run = ReviewHostComponent::generator()->stageInline();

    AiGeneratorFake::reset();

    return $run;
}

/**
 * Stage two rows (as user 1): the call for A fails with an error that names a
 * host, B is ready. A run whose every row errored is not staged at all.
 */
function stageRunWithAnError(): SolarisBatchRun
{
    signInReviewer();

    EchoGeneratorFake::using(fn (array $rows): array => $rows[0]['name'] === 'a'
        ? throw new RuntimeException('provider at 10.0.0.7 refused')
        : ['records' => [['_index' => 0, 'name' => 'Bolt', 'description' => 'Screws']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Describe the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->perCall(1))
        ->resultsTo(Create::records())
        ->stageInline();

    AiGeneratorFake::reset();

    return $run;
}

function reviewRow(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

function reviewComponent(SolarisBatchRun $run): Testable
{
    return Livewire::test(ReviewStagedRun::class, ['runId' => $run->id]);
}

// ── Rendering ────────────────────────────────────────────────────

it('lists the staged rows with a column per schema field and a status badge', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->assertOk()
        ->assertCanSeeTableRecords($run->stagedRecords()->get())
        ->assertTableColumnExists('proposed.name')
        ->assertTableColumnExists('proposed.description')
        ->assertTableColumnExists('status')
        ->assertTableColumnStateSet('proposed.name', 'Acme', reviewRow($run, 0))
        ->assertTableColumnFormattedStateSet('status', 'Ready', reviewRow($run, 0))
        ->assertTableColumnFormattedStateSet('status', 'Failed', reviewRow($run, 3))
        ->assertSee('Acme')
        ->assertSee(Str::limit(str_repeat('Lifting things up high. ', 10), ReviewStagedRun::TRUNCATE_AT));
});

it('shows the counts per status and the commented rows', function () {
    $run = stageReviewRun();
    reviewRow($run, 0)->addDraftComment('Shorter');
    reviewRow($run, 1)->exclude();
    reviewRow($run, 2)->update(['comments' => [['text' => 'Old', 'turn' => 1, 'outcome' => 'updated', 'changed' => []]]]);

    $component = reviewComponent($run);

    expect($component->instance()->counts())->toBe([
        'ready' => 2,
        'failed' => 1,
        'excluded' => 1,
        'commented' => 2,
        'drafts' => 1,
    ]);

    $component->assertSee('Approve & write 2 rows');
});

it('marks the rows with a draft comment and the rows changed in the last turn', function () {
    $run = stageReviewRun();
    reviewRow($run, 0)->addDraftComment('Shorter');
    reviewRow($run, 1)->update(['changed_in_turn' => 2]);
    reviewRow($run, 2)->update(['changed_in_turn' => 1]);
    $run->update(['meta' => [...$run->meta, 'staging' => [...$run->meta['staging'], 'turn' => 2]]]);

    reviewComponent($run)
        ->assertTableColumnStateSet('draft', true, reviewRow($run, 0))
        ->assertTableColumnStateSet('draft', false, reviewRow($run, 1))
        ->assertTableColumnStateSet('changed', true, reviewRow($run, 1))
        ->assertTableColumnStateSet('changed', false, reviewRow($run, 2))
        ->assertTableColumnStateSet('changed', false, reviewRow($run, 0));
});

it('shows ready, failed, commented and excluded rows on their tabs, every row on All', function () {
    $run = stageReviewRun();
    [$a, $b, $c, $d] = [reviewRow($run, 0), reviewRow($run, 1), reviewRow($run, 2), reviewRow($run, 3)];
    $a->addDraftComment('Shorter');
    $b->exclude();
    $c->update(['comments' => [['text' => 'Old', 'turn' => 1, 'outcome' => 'updated', 'changed' => []]]]);

    reviewComponent($run)
        ->assertSet('activeTab', 'all')
        ->assertCanSeeTableRecords([$a, $b, $c, $d])
        ->set('activeTab', 'ready')
        ->assertCanSeeTableRecords([$a, $c])->assertCanNotSeeTableRecords([$b, $d])
        ->set('activeTab', 'failed')
        ->assertCanSeeTableRecords([$d])->assertCanNotSeeTableRecords([$a, $b, $c])
        ->set('activeTab', 'excluded')
        ->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a, $c, $d])
        ->set('activeTab', 'commented')
        ->assertCanSeeTableRecords([$a, $c])->assertCanNotSeeTableRecords([$b, $d])
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$a, $b, $c, $d]);
});

it('shows a tab per state with its icon and the run\'s count, and no state filter', function () {
    $run = stageReviewRun();
    reviewRow($run, 1)->exclude();

    $component = reviewComponent($run);

    expect($component->instance()->tabs())->toBe([
        'all' => ['icon' => 'heroicon-o-queue-list', 'color' => 'gray', 'count' => 4],
        'ready' => ['icon' => 'heroicon-o-check-circle', 'color' => 'success', 'count' => 2],
        'failed' => ['icon' => 'heroicon-o-x-circle', 'color' => 'danger', 'count' => 1],
        'commented' => ['icon' => 'heroicon-o-chat-bubble-left', 'color' => 'primary', 'count' => 0],
        'excluded' => ['icon' => 'heroicon-o-eye-slash', 'color' => 'gray', 'count' => 1],
    ]);

    $component->assertSeeHtml('wire:click="$set(\'activeTab\', \'failed\')"')
        ->assertSee(['All', 'Ready', 'Failed', 'Commented', 'Excluded']);

    expect($component->instance()->getTable()->getFilters())->toBe([]);
});

it('renders the overridden icons of the tabs, the row actions and the markers', function () {
    FilamentIcon::register([
        'solaris::review.tab.ready' => 'heroicon-o-hand-thumb-up',
        'solaris::review.row.open' => new HtmlString('<svg data-test="row-open"></svg>'),
        'solaris::review.row.exclude' => new HtmlString('<svg data-test="row-exclude"></svg>'),
        'solaris::review.column.draft' => new HtmlString('<svg data-test="draft"></svg>'),
    ]);
    $run = stageReviewRun();
    reviewRow($run, 0)->addDraftComment('Shorter');

    $component = reviewComponent($run);

    expect($component->instance()->tabs()['ready']['icon'])->toBe('heroicon-o-hand-thumb-up')
        ->and($component->instance()->tabs()['all']['icon'])->toBe('heroicon-o-queue-list');

    $component->assertSeeHtml('data-test="row-open"')
        ->assertSeeHtml('data-test="row-exclude"')
        ->assertSeeHtml('data-test="draft"');
});

it('ignores an unknown tab', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->set('activeTab', 'bogus')
        ->assertCanSeeTableRecords([reviewRow($run, 0), reviewRow($run, 3)]);
});

it('searches the proposed values, case-insensitively', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->searchTable('screw')
        ->assertCanSeeTableRecords([reviewRow($run, 1)])
        ->assertCanNotSeeTableRecords([reviewRow($run, 0), reviewRow($run, 2)])
        ->searchTable('ACME')
        ->assertCanSeeTableRecords([reviewRow($run, 0)])
        ->assertCanNotSeeTableRecords([reviewRow($run, 1)]);
});

// ── Row actions ──────────────────────────────────────────────────

it('opens a row on click, showing source, proposed values, reason and history', function () {
    $run = stageReviewRun();
    $d = reviewRow($run, 3);
    $d->update(['comments' => [['text' => 'It is a category', 'sent_at' => now()->toIso8601String(), 'turn' => 1, 'outcome' => 'failed', 'changed' => [], 'reason' => 'still not']]]);

    reviewComponent($run)
        ->mountTableAction('review', $d)
        ->assertMountedActionModalSee(['Row 4', 'Source', 'Proposed', 'not a category', 'It is a category', 'still not', 'Turn 1']);
});

it('flags the rows of a failed AI call as errors and shows them generically in the tooltip and the row modal, raw only in debug mode', function (bool $debug) {
    config()->set('app.debug', $debug);
    $run = stageRunWithAnError();

    $row = reviewRow($run, 0);
    $generic = (string) filament_solaris_trans('reviews.page.problem_error');

    expect($row->status)->toBe(StagedRecordStatus::Failed)
        ->and($row->is_error)->toBeTrue()
        ->and($row->reason)->toContain('10.0.0.7');

    $component = reviewComponent($run);
    $tooltip = $component->instance()->getTable()->getColumn('status')->record($row)->getTooltip();

    expect($tooltip)->toBe($debug ? $row->reason : $generic);

    $component->mountTableAction('review', $row);
    $debug
        ? $component->assertMountedActionModalSee('10.0.0.7')
        : $component->assertMountedActionModalSee($generic)->assertMountedActionModalDontSee('10.0.0.7');
})->with(['production' => [false], 'debug' => [true]]);

it('tells the run\'s owner above the table how many rows failed with an error, and the first error', function () {
    config()->set('app.debug', false);
    $run = stageRunWithAnError();

    reviewComponent($run)
        ->assertSee(filament_solaris_trans_choice('review.errors.heading', 1, ['count' => 1]))
        ->assertSee('provider at 10.0.0.7 refused');
});

it('shows another reviewer the generic error text instead of the error, raw only in debug mode', function (bool $debug) {
    config()->set('app.debug', $debug);
    $run = stageRunWithAnError();
    $colleague = signInReviewer(2);

    expect($run->stagedErrorSummary($colleague))->toBe([
        'count' => 1,
        'reason' => $debug ? 'provider at 10.0.0.7 refused' : (string) filament_solaris_trans('reviews.page.problem_error'),
    ]);
})->with(['production' => [false], 'debug' => [true]]);

it('shows no error callout when no row failed with an error', function () {
    $run = stageReviewRun();

    reviewComponent($run)->assertDontSee(filament_solaris_trans_choice('review.errors.heading', 1, ['count' => 1]));
});

it('keeps an AI failure reason as written in the tooltip and the row modal', function () {
    config()->set('app.debug', false);
    $run = stageReviewRun();
    $row = reviewRow($run, 3);

    expect($row->is_error)->toBeFalse();

    $component = reviewComponent($run);

    expect($component->instance()->getTable()->getColumn('status')->record($row)->getTooltip())->toBe('not a category');

    $component->mountTableAction('review', $row)->assertMountedActionModalSee('not a category');
});

it('adds a draft comment from the row modal, appending to an existing draft', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $a->addDraftComment('First');

    reviewComponent($run)
        ->callTableAction('review', $a, data: ['comment' => 'Second'])
        ->assertHasNoTableActionErrors();

    expect($a->refresh()->draft_comment)->toBe("First\nSecond");
});

it('excludes and includes a row', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $d = reviewRow($run, 3);

    $component = reviewComponent($run)
        ->callTableAction('exclude', $a)
        ->callTableAction('exclude', $d);

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Excluded)
        ->and($d->refresh()->status)->toBe(StagedRecordStatus::Excluded);

    $component->assertTableActionHidden('exclude', $a)
        ->assertTableActionVisible('include', $a)
        ->callTableAction('include', $a)
        ->callTableAction('include', $d);

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Ready)
        ->and($d->refresh()->status)->toBe(StagedRecordStatus::Failed);
});

it('excludes and includes a row from its modal', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);

    reviewComponent($run)
        ->callAction([TestAction::make('review')->table($a), TestAction::make('excludeInModal')]);

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Excluded);

    reviewComponent($run)
        ->callAction([TestAction::make('review')->table($a), TestAction::make('includeInModal')]);

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Ready);
});

// ── Row navigation ───────────────────────────────────────────────

it('moves to the next and the previous row from the row modal', function () {
    $run = stageReviewRun();
    [$a, $b] = [reviewRow($run, 0), reviewRow($run, 1)];

    reviewComponent($run)
        ->mountAction(TestAction::make('review')->table($a))
        ->callAction(TestAction::make('nextRow'))
        ->assertActionMounted(TestAction::make('review')->table($b))
        ->callAction(TestAction::make('previousRow'))
        ->assertActionMounted(TestAction::make('review')->table($a));
});

it('shows where the row is in the table in the heading, and disables previous on the first row and next on the last', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->mountAction(TestAction::make('review')->table(reviewRow($run, 0)))
        ->assertMountedActionModalSee('Row 1 · 1 of 4')
        ->assertActionDisabled(TestAction::make('previousRow'))
        ->assertActionEnabled(TestAction::make('nextRow'));

    reviewComponent($run)
        ->mountAction(TestAction::make('review')->table(reviewRow($run, 3)))
        ->assertMountedActionModalSee('Row 4 · 4 of 4')
        ->assertActionEnabled(TestAction::make('previousRow'))
        ->assertActionDisabled(TestAction::make('nextRow'));
});

it('follows the table\'s filter and sort, across pages', function () {
    $run = stageReviewRun();
    [$a, $b, $c] = [reviewRow($run, 0), reviewRow($run, 1), reviewRow($run, 2)];
    $b->exclude();

    reviewComponent($run)
        ->set('activeTab', 'ready')
        ->sortTable('position', 'desc')
        ->set('tableRecordsPerPage', 1)
        ->mountAction(TestAction::make('review')->table($c))
        ->assertMountedActionModalSee('Row 3 · 1 of 2')
        ->callAction(TestAction::make('nextRow'))
        ->assertActionMounted(TestAction::make('review')->table($a));
});

it('keeps a typed comment as the row\'s draft when moving on', function () {
    $run = stageReviewRun();
    [$a, $b] = [reviewRow($run, 0), reviewRow($run, 1)];

    reviewComponent($run)
        ->mountAction(TestAction::make('review')->table($a))
        ->fillForm(['comment' => 'Shorter please'])
        ->callAction(TestAction::make('nextRow'))
        ->assertActionMounted(TestAction::make('review')->table($b));

    expect($a->refresh()->draft_comment)->toBe('Shorter please')
        ->and($b->refresh()->draft_comment)->toBeNull();
});

it('moves on to the next row after excluding from the modal, and closes on the last row', function () {
    $run = stageReviewRun();
    [$a, $b, $d] = [reviewRow($run, 0), reviewRow($run, 1), reviewRow($run, 3)];

    reviewComponent($run)
        ->mountAction(TestAction::make('review')->table($a))
        ->callAction(TestAction::make('excludeInModal'))
        ->assertActionMounted(TestAction::make('review')->table($b))
        ->assertActionVisible(TestAction::make('excludeInModal'))
        ->assertActionHidden(TestAction::make('includeInModal'));

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Excluded);

    reviewComponent($run)
        ->mountAction(TestAction::make('review')->table($d))
        ->callAction(TestAction::make('excludeInModal'))
        ->assertSet('mountedActions', []);

    expect($d->refresh()->status)->toBe(StagedRecordStatus::Excluded);
});

it('keeps its place when the excluded row leaves the filtered table', function () {
    $run = stageReviewRun();
    [$a, $b] = [reviewRow($run, 0), reviewRow($run, 1)];

    reviewComponent($run)
        ->set('activeTab', 'ready')
        ->mountAction(TestAction::make('review')->table($a))
        ->callAction(TestAction::make('excludeInModal'))
        ->assertActionMounted(TestAction::make('review')->table($b));
});

it('shows the next row\'s own exclude / include action after moving on from an excluded row', function () {
    $run = stageReviewRun();
    [$a, $b] = [reviewRow($run, 0), reviewRow($run, 1)];
    $a->exclude();

    reviewComponent($run)
        ->mountAction(TestAction::make('review')->table($a))
        ->assertActionVisible(TestAction::make('includeInModal'))
        ->assertActionHidden(TestAction::make('excludeInModal'))
        ->callAction(TestAction::make('nextRow'))
        ->assertActionMounted(TestAction::make('review')->table($b))
        ->assertActionVisible(TestAction::make('excludeInModal'))
        ->assertActionHidden(TestAction::make('includeInModal'));
});

// ── Bulk actions ─────────────────────────────────────────────────

it('appends a bulk comment to each selected row\'s draft', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $b = reviewRow($run, 1);
    $c = reviewRow($run, 2);
    $a->addDraftComment('Own note');

    reviewComponent($run)
        ->callTableBulkAction('comment', [$a, $b], data: ['comment' => 'Use a formal tone'])
        ->assertHasNoTableBulkActionErrors();

    expect($a->refresh()->draft_comment)->toBe("Own note\nUse a formal tone")
        ->and($b->refresh()->draft_comment)->toBe('Use a formal tone')
        ->and($c->refresh()->draft_comment)->toBeNull();
});

it('excludes, includes and clears drafts in bulk, touching the run', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $b = reviewRow($run, 1);
    $a->addDraftComment('x');
    $b->addDraftComment('y');

    $this->travel(5)->days();

    $component = reviewComponent($run)->callTableBulkAction('exclude', [$a, $b]);

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Excluded)
        ->and($b->refresh()->status)->toBe(StagedRecordStatus::Excluded)
        ->and($run->fresh()->updated_at->isToday())->toBeTrue();

    $component->callTableBulkAction('include', [$a, $b])
        ->callTableBulkAction('clearDraft', [$a, $b]);

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Ready)
        ->and($a->draft_comment)->toBeNull()
        ->and($b->refresh()->draft_comment)->toBeNull();
});

// ── The host seam ────────────────────────────────────────────────

it('asks its host to refine with the general message', function () {
    $run = stageReviewRun();
    reviewRow($run, 0)->addDraftComment('Shorter');

    reviewComponent($run)
        ->set('message', 'Use a formal tone.')
        ->callAction('submitReview')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine', message: 'Use a formal tone.');
});

it('refuses to submit a review without commented rows, with the hint', function () {
    $run = stageReviewRun();
    reviewRow($run, 0)->addDraftComment('Excluded anyway');
    reviewRow($run, 0)->exclude();

    reviewComponent($run)
        ->set('message', 'Only a message')
        ->callAction('submitReview')
        ->assertNotDispatched(ReviewStagedRun::REQUESTED)
        ->assertNotified('Comment on rows, or select rows and comment on them, before submitting the review.');
});

it('asks its host to approve and to discard', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->callAction('approve')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->callAction('discard')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null);
});

it('refines through the host, which answers so the component refreshes', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $a->addDraftComment('Shorter');

    AiGenerator::fake(['records' => [['_row' => $a->id, 'name' => 'Acme', 'description' => 'Firm']], 'failed' => []]);

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine', message: 'Be brief.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true);

    AiGenerator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Be brief.'));

    expect($a->refresh()->proposed)->toBe(['name' => 'Acme', 'description' => 'Firm'])
        ->and($a->draft_comment)->toBeNull();

    // The component, told by its host, clears the sent message and shows the change.
    reviewComponent($run)
        ->set('message', 'Be brief.')
        ->dispatch(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true)
        ->assertSet('message', null)
        ->assertTableColumnStateSet('changed', true, $a)
        ->assertTableColumnStateSet('proposed.description', 'Firm', $a);
});

it('keeps the message when the host could not refine, and ignores other runs', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->set('message', 'Keep me')
        ->dispatch(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: false)
        ->assertSet('message', 'Keep me')
        ->dispatch(ReviewStagedRun::UPDATED, runId: 'another-run', operation: 'refine', ok: true)
        ->assertSet('message', 'Keep me');
});

it('shows the translated refusal when the host refines without comments', function () {
    $run = stageReviewRun();

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine', message: null)
        ->assertNotified('Comment on rows, or select rows and comment on them, before submitting the review.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: false);

    AiGenerator::assertNotCalled();
});

it('approves through the host, writing the ready rows', function () {
    $run = stageReviewRun();
    reviewRow($run, 1)->exclude();

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['Acme', 'Crane'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed);

    // The component now shows the review as closed, without its actions.
    reviewComponent($run)
        ->assertSee('This review is closed')
        ->assertActionHidden('approve')
        ->assertActionHidden('submitReview');
});

it('discards through the host', function () {
    $run = stageReviewRun();

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null)
        ->assertNotified('Review discarded. Nothing was written.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'discard', ok: true);

    expect(SeedCategory::query()->count())->toBe(0)
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Discarded)
        ->and($run->stagedRecords()->count())->toBe(0);
});

it('refuses a second approve through the host with the translated message', function () {
    $run = stageReviewRun();
    $run->update(['status' => BatchRunStatus::Discarded]);

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertNotified('This run is not awaiting review (status: discarded).')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: false);
});

// ── Ownership ────────────────────────────────────────────────────

it('cannot be mounted by another user, or by a guest', function (?int $actingId) {
    $run = stageReviewRun();

    auth()->logout();
    if ($actingId !== null) {
        signInReviewer($actingId);
    }

    reviewComponent($run)->assertForbidden();
})->with(['another user' => [2], 'a guest' => [null]]);

it('refuses every action once the acting user is no longer the owner', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);

    $component = reviewComponent($run);

    signInReviewer(2);

    $component->call('mountAction', 'exclude', [], ['table' => true, 'recordKey' => (string) $a->getKey()])
        ->assertForbidden();

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Ready);
});

it('refuses the host operations of another user', function () {
    $run = stageReviewRun();
    $host = Livewire::test(ReviewHostComponent::class, ['runId' => $run->id]);

    signInReviewer(2);

    $host->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null)
        ->assertNotified('This review belongs to another user.');

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged);
});

it('hides the row and bulk actions of a run that left review meanwhile', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);

    $component = reviewComponent($run);
    $run->update(['status' => BatchRunStatus::Discarded]);

    $component->callTableAction('exclude', $a)
        ->assertSee('This review is closed')
        ->assertTableActionHidden('exclude', $a)
        ->assertTableBulkActionHidden('comment');

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Ready);
});

it('is registered under its Livewire name', function () {
    $run = stageReviewRun();

    Livewire::test('filament-solaris.review-staged-run', ['runId' => $run->id])->assertOk();
});

// ── Fix round 1: authorisation in the host, error messages, polish ──

it('refuses another user calling the host with the owner\'s run, even when the host builds the generator for the owner', function () {
    $run = stageReviewRun();
    ReviewHostComponent::$forRunOwner = true;

    $host = Livewire::test(ReviewHostComponent::class, ['runId' => $run->id]);

    signInReviewer(2);

    $host->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null)
        ->assertNotified('This review belongs to another user.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'discard', ok: false);

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(ReviewHostComponent::$built)->toBe(0);
});

it('ignores a request for a run other than the one the host opened', function () {
    $run = stageReviewRun();
    $other = stageReviewRun();

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $other->id, operation: 'discard', message: null)
        ->assertNotDispatched(ReviewStagedRun::UPDATED);

    expect($other->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(ReviewHostComponent::$built)->toBe(0);
});

it('does not let the client change the run the host opened', function () {
    $run = stageReviewRun();

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->set('stagedReviewRunId', 'another-run');
})->throws(CannotUpdateLockedPropertyException::class);

it('refuses a run without a user in the review UI', function () {
    $run = stageReviewRun();
    $run->update(['user_id' => null]);

    reviewComponent($run)->assertForbidden();

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null)
        ->assertNotified('This run has no owner, so it cannot be reviewed here.');

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(ReviewHostComponent::$built)->toBe(0);
});

it('shows only the translated failure title for an unexpected error, the message in debug mode only', function (bool $debug) {
    config()->set('app.debug', $debug);
    $run = stageReviewRun();
    reviewRow($run, 0)->addDraftComment('Shorter');

    AiGenerator::fakeError('secret provider detail');

    $expected = Notification::make()->danger()->title('The AI could not revise the rows.');
    if ($debug) {
        $expected->body('secret provider detail');
    }

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine', message: null)
        ->assertNotified($expected)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: false);
})->with(['production' => [false], 'debug' => [true]]);

it('disables the review buttons while the host works on a request, with a timeout', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->assertSeeHtml('x-on:solaris-review-requested.window')
        ->assertSeeHtml('x-on:solaris-review-updated.window')
        ->assertSeeHtml('x-bind:inert="pending"')
        ->assertSeeHtml((string) ReviewStagedRun::PENDING_TIMEOUT_MS);
});

it('limits the length of comments and of the message', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $tooLong = str_repeat('x', ReviewStagedRun::COMMENT_MAX_LENGTH + 1);

    reviewComponent($run)
        ->callTableAction('review', $a, data: ['comment' => $tooLong])
        ->assertHasTableActionErrors(['comment' => 'max']);

    reviewComponent($run)
        ->callTableBulkAction('comment', [$a], data: ['comment' => $tooLong])
        ->assertHasTableBulkActionErrors(['comment' => 'max']);

    expect($a->refresh()->draft_comment)->toBeNull();

    $a->addDraftComment('Shorter');

    reviewComponent($run)
        ->assertSeeHtml('maxlength="'.ReviewStagedRun::MESSAGE_MAX_LENGTH.'"')
        ->set('message', str_repeat('x', ReviewStagedRun::MESSAGE_MAX_LENGTH + 1))
        ->callAction('submitReview')
        ->assertHasErrors(['message' => 'max'])
        ->assertNotDispatched(ReviewStagedRun::REQUESTED);
});

it('excludes, includes and clears drafts in bulk with one query each, scoped to the run', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $d = reviewRow($run, 3);
    $a->addDraftComment('x');

    $component = reviewComponent($run);
    $this->travel(1)->minute(); // so the run's touch changes updated_at

    DB::enableQueryLog();
    $component->callTableBulkAction('exclude', [$a, $d]);
    $updates = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_starts_with(strtolower($q['query']), 'update'))->values();
    DB::disableQueryLog();

    expect($updates)->toHaveCount(2) // the rows, then the run's touch
        ->and($updates[0]['query'])->toContain('batch_run_id')
        ->and($a->refresh()->status)->toBe(StagedRecordStatus::Excluded)
        ->and($d->refresh()->status)->toBe(StagedRecordStatus::Excluded);

    $component->callTableBulkAction('include', [$a, $d])->callTableBulkAction('clearDraft', [$a]);

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Ready)
        ->and($d->refresh()->status)->toBe(StagedRecordStatus::Failed)
        ->and($a->draft_comment)->toBeNull();
});

it('translates the run status of a closed review', function () {
    $run = stageReviewRun();
    $run->update(['status' => BatchRunStatus::Discarded]);

    app()->setLocale('nl');

    reviewComponent($run)->assertSee('Deze review is afgesloten (status: verworpen).');
});

// ── Apply guidance to all rows (spec 64) ─────────────────────────

it('names the rows it applies to: the tab and the search, without excluded rows', function () {
    $run = stageReviewRun();
    reviewRow($run, 1)->exclude();

    reviewComponent($run)
        ->set('message', 'Be formal.')
        ->assertActionHasLabel('applyToAll', 'Apply to all 3 rows')
        ->set('activeTab', 'ready')
        ->assertActionHasLabel('applyToAll', 'Apply to 2 rows on Ready')
        ->set('activeTab', 'failed')
        ->assertActionHasLabel('applyToAll', 'Apply to 1 row on Failed')
        ->set('activeTab', 'all')
        ->searchTable('acme')
        ->assertActionHasLabel('applyToAll', 'Apply to 1 row');
});

it('asks its host to apply the message to exactly the rows it shows', function () {
    $run = stageReviewRun();
    [$a, $b, $c, $d] = [reviewRow($run, 0), reviewRow($run, 1), reviewRow($run, 2), reviewRow($run, 3)];
    $c->exclude();

    reviewComponent($run)
        ->set('message', 'Be formal.')
        ->callAction('applyToAll')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine_all', message: 'Be formal.', rows: [(string) $a->id, (string) $b->id, (string) $d->id]);

    reviewComponent($run)
        ->set('message', 'Be formal.')
        ->set('activeTab', 'ready')
        ->searchTable('screw')
        ->callAction('applyToAll')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine_all', message: 'Be formal.', rows: [(string) $b->id]);
});

it('is disabled without a message or without rows to send, next to Submit review', function () {
    $run = stageReviewRun();
    reviewRow($run, 3)->exclude();

    reviewComponent($run)
        ->assertActionVisible('applyToAll')
        ->assertActionDisabled('applyToAll')
        ->set('message', '   ')
        ->assertActionDisabled('applyToAll')
        ->set('message', 'Be formal.')
        ->assertActionEnabled('applyToAll')
        ->set('activeTab', 'excluded')
        ->assertActionDisabled('applyToAll')
        ->set('activeTab', 'failed')
        ->assertActionDisabled('applyToAll')
        ->set('activeTab', 'all')
        ->searchTable('nothing matches this')
        ->assertActionDisabled('applyToAll')
        ->callAction('applyToAll')
        ->assertNotDispatched(ReviewStagedRun::REQUESTED);

    // The message field updates the button while typing.
    expect(reviewComponent($run)->instance()->getSchema('messageForm')->getComponent('message')->isLive())->toBeTrue();
});

it('confirms how many rows and calls it sends', function () {
    $run = stageReviewRun(); // 4 rows, 10 per call

    reviewComponent($run)
        ->set('message', 'Be formal.')
        ->mountAction('applyToAll')
        ->assertMountedActionModalSee(['Apply the message to these rows?', 'This sends 4 rows to the AI in 1 call.']);

    $perRow = stageRunWithAnError(); // 2 rows, 1 per call

    reviewComponent($perRow)
        ->set('message', 'Be formal.')
        ->mountAction('applyToAll')
        ->assertMountedActionModalSee('This sends 2 rows to the AI in 2 calls.');

    reviewComponent($perRow)
        ->set('message', 'Be formal.')
        ->set('activeTab', 'ready')
        ->mountAction('applyToAll')
        ->assertMountedActionModalSee('This sends 1 row to the AI in 1 call.');
});

it('confirms the rows only when the run\'s config cannot be read', function () {
    $run = stageReviewRun();
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'config' => null]]]);

    reviewComponent($run)
        ->set('message', 'Be formal.')
        ->mountAction('applyToAll')
        ->assertMountedActionModalSee('This sends 4 rows to the AI. Each row gets the message');
});

it('limits the length of the message it applies', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->set('message', str_repeat('x', ReviewStagedRun::MESSAGE_MAX_LENGTH + 1))
        ->callAction('applyToAll')
        ->assertHasErrors(['message' => 'max'])
        ->assertNotDispatched(ReviewStagedRun::REQUESTED);
});

it('applies the message through the host: drafts combined, history marked, message cleared', function () {
    $run = stageReviewRun();
    [$a, $b, $c, $d] = [reviewRow($run, 0), reviewRow($run, 1), reviewRow($run, 2), reviewRow($run, 3)];
    $b->addDraftComment('Shorter');
    $c->exclude();

    AiGenerator::fake(['records' => [
        ['_row' => $a->id, 'name' => 'Acme', 'description' => 'Formal firm'],
        ['_row' => $b->id, 'name' => 'Bolt', 'description' => 'Bolts'],
    ], 'failed' => []]);

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine_all', message: 'Be formal.', rows: [(string) $a->id, (string) $b->id, (string) $c->id])
        ->assertNotified('The AI revised the rows.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: true);

    AiGenerator::assertCalledTimes(1);
    AiGenerator::assertCalledWithRows(fn (array $rows): bool => array_column($rows, '_comment') === ['Be formal.', "Shorter\n\nBe formal."]);

    expect($a->refresh()->proposed)->toBe(['name' => 'Acme', 'description' => 'Formal firm'])
        ->and($a->comments[0])->toMatchArray(['text' => 'Be formal.', 'scope' => 'all'])
        ->and($b->refresh()->draft_comment)->toBeNull()
        ->and($c->refresh()->comments)->toBe([])
        ->and($d->refresh()->comments)->toBe([]);

    // The component clears the sent message and shows the entry as sent to all rows.
    reviewComponent($run)
        ->set('message', 'Be formal.')
        ->dispatch(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: true)
        ->assertSet('message', null)
        ->mountTableAction('review', $a)
        ->assertMountedActionModalSee(['Sent to all rows', 'Be formal.']);
});

it('keeps the message when applying it failed', function () {
    $run = stageReviewRun();

    reviewComponent($run)
        ->set('message', 'Keep me')
        ->dispatch(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: false)
        ->assertSet('message', 'Keep me');
});

it('ignores row ids the host may not send, refusing when none is left', function () {
    $run = stageReviewRun();
    $other = stageReviewRun();
    $excluded = reviewRow($run, 0);
    $excluded->exclude();

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine_all', message: 'Be formal.', rows: [(string) $excluded->id, (string) reviewRow($other, 0)->id, 'x'])
        ->assertNotified('Write a message to the AI, and show the rows to apply it to.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: false);

    AiGenerator::assertNotCalled();
});

it('refuses to apply the message to a closed run', function () {
    $run = stageReviewRun();
    $a = reviewRow($run, 0);
    $run->update(['status' => BatchRunStatus::Discarded]);

    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine_all', message: 'Be formal.', rows: [(string) $a->id])
        ->assertNotified('This run is not awaiting review (status: discarded).')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: false);

    reviewComponent($run)->assertActionHidden('applyToAll');

    AiGenerator::assertNotCalled();
});
