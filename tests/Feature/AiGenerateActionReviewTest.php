<?php

use Filament\Actions\Testing\TestAction;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\StoredImage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\OtherReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\OwnedReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewRowGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 59: AiGenerateAction ->withPreview() stages the run and opens the review
 * overlay (a nested action rendering the review component). The overlay's Alpine
 * relay turns the component's `solaris-review-requested` event into
 * callMountedAction({reviewRunId, reviewOperation, reviewMessage}) — the tests
 * send that call directly (no browser).
 */

beforeEach(function () {
    Sleep::fake();
    AiGenerateActionFake::reset();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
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
    AiGenerateActionFake::reset();
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function actAsReviewer(int $id = 1): User
{
    $user = User::query()->find($id) ?? new User;
    $user->id = $id;
    $user->save();
    test()->actingAs($user);

    return $user;
}

/** The two staged import rows, as the fake answers the staging call. */
function stagedImportResponse(): array
{
    return [
        'records' => [
            ['_index' => 0, 'name' => 'Acme', 'description' => 'A company'],
            ['_index' => 1, 'name' => 'Bolt', 'description' => 'Screws'],
        ],
        'failed' => [],
    ];
}

function stagedRow(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

/**
 * Click the import action (tone: formal) as user 1: the run is staged and the overlay opens.
 *
 * @return array{0: Testable, 1: SolarisBatchRun}
 */
function openImportReview(): array
{
    actAsReviewer();
    AiGenerateAction::fakeEach([stagedImportResponse()]);

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->callAction('reviewImport', ['tone' => 'formal']);

    return [$page, SolarisBatchRun::sole()];
}

/** What the overlay's Alpine relay sends when the review component asks for an operation. */
function relayReview(Testable $page, string $runId, string $operation, ?string $message = null): Testable
{
    return $page->callMountedAction([
        'reviewRunId' => $runId,
        'reviewOperation' => $operation,
        'reviewMessage' => $message,
    ]);
}

function overlayMounted(): array
{
    return [TestAction::make('reviewImport'), TestAction::make(AiGenerateAction::REVIEW_ACTION)];
}

// ── The overlay ──────────────────────────────────────────────────

it('spike: the action mounts its nested review action, whose modal renders the review component and its table', function () {
    [$page, $run] = openImportReview();

    $page->assertActionMounted(overlayMounted())
        ->assertSet('mountedActions.1.arguments.runId', $run->id)
        ->assertMountedActionModalSeeHtml('solaris-review-requested.window')
        ->assertMountedActionModalSee(['Review the generated rows', 'Acme', 'Bolt', 'Screws']);

    // The table inside the overlay opens its own row modal (the component's own action stack).
    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])
        ->mountTableAction('review', stagedRow($run, 0))
        ->assertMountedActionModalSee(['Row 1', 'A company']);
});

it('stages the run without writing, as a full-screen modal by default', function () {
    [$page, $run] = openImportReview();

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->action_name)->toBe('reviewImport')
        ->and($run->meta['userInput'])->toBe(['tone' => 'formal'])
        ->and($run->stagedRecords()->count())->toBe(2)
        ->and(SeedCategory::count())->toBe(0);

    AiGenerateAction::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'formal tone'));

    $overlay = $page->instance()->getMountedAction();

    expect($overlay->getName())->toBe(AiGenerateAction::REVIEW_ACTION)
        ->and($overlay->isModalSlideOver())->toBeFalse()
        ->and($overlay->getModalWidth())->toBe(Width::Screen)
        // Filament gives a full-screen modal no scrolling of its own: the overlay's window scrolls.
        ->and($overlay->getExtraModalWindowAttributeBag()->get('style'))->toContain('overflow-y: auto')
        // Only an explicit close (or approve / discard) ends the overlay.
        ->and($overlay->isModalClosedByClickingAway())->toBeFalse()
        ->and($overlay->isModalClosedByEscaping())->toBeFalse();
});

it('opens no overlay but notifies the error when every row failed with an error', function () {
    actAsReviewer();
    AiGenerateAction::fakeError('credit balance is too low');

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->callAction('reviewImport', ['tone' => 'formal']);

    $page->assertSet('mountedActions', [])
        ->assertNotified(filament_solaris_trans('notifications.error'));

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Failed)
        ->and(SeedCategory::count())->toBe(0);
});

it('shows the overlay as a slide-over with ->previewSlideOver()', function () {
    actAsReviewer();
    AiGenerateAction::fakeEach([[
        'records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A'], ['_index' => 1, 'name' => 'Bolt', 'description' => 'B']],
        'failed' => [],
    ]]);

    $page = Livewire::test(ReviewGenerateComponent::class)->callAction('reviewSlideOver');

    $overlay = $page->instance()->getMountedAction();

    expect($overlay->getName())->toBe(AiGenerateAction::REVIEW_ACTION)
        ->and($overlay->isModalSlideOver())->toBeTrue();

    $page->assertMountedActionModalSee(['Acme', 'Bolt']);
});

// ── Refine, approve, discard through the overlay ────────────────

it('refines the commented rows and keeps the overlay open', function () {
    [$page, $run] = openImportReview();
    $acme = stagedRow($run, 0);

    // Comment on a row and submit the review in the component: it asks its host.
    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])
        ->callTableAction('review', $acme, data: ['comment' => 'Shorter'])
        ->set('message', 'Be brief.')
        ->callAction('submitReview')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine', message: 'Be brief.');

    AiGenerateAction::fake(['records' => [['_row' => $acme->id, 'name' => 'Acme', 'description' => 'Firm']], 'failed' => []]);

    relayReview($page, $run->id, 'refine', 'Be brief.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true)
        ->assertNotified((string) filament_solaris_trans('review.notifications.refined'))
        ->assertActionMounted(overlayMounted());

    // The generator was rebuilt from the action and the run's stored user input.
    AiGenerateAction::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Be brief.')
        && str_contains($prompt->agent->instructions(), 'formal tone'));

    expect($acme->refresh()->proposed)->toBe(['name' => 'Acme', 'description' => 'Firm'])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::count())->toBe(0);

    // Told by its host, the component shows the refined value.
    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true)
        ->assertTableColumnStateSet('proposed.description', 'Firm', $acme)
        ->assertSee('Firm');
});

it('applies the message to all rows of the tab through the overlay, which stays open', function () {
    [$page, $run] = openImportReview();
    [$acme, $bolt] = [stagedRow($run, 0), stagedRow($run, 1)];
    $bolt->addDraftComment('Shorter');

    // The component asks its host with the rows it shows; the overlay relays them.
    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])
        ->set('message', 'Be formal.')
        ->callAction('applyToAll')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine_all', message: 'Be formal.', rows: [(string) $acme->id, (string) $bolt->id]);

    $page->assertMountedActionModalSeeHtml('reviewRows: $event.detail.rows ?? null');

    AiGenerateAction::fake(['records' => [
        ['_row' => $acme->id, 'name' => 'Acme', 'description' => 'Firm'],
        ['_row' => $bolt->id, 'name' => 'Bolt', 'description' => 'Bolts'],
    ], 'failed' => []]);

    $page->callMountedAction([
        'reviewRunId' => $run->id,
        'reviewOperation' => 'refine_all',
        'reviewMessage' => 'Be formal.',
        'reviewRows' => [(string) $acme->id, (string) $bolt->id],
    ])
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: true)
        ->assertNotified((string) filament_solaris_trans('review.notifications.refined_all'))
        ->assertActionMounted(overlayMounted());

    AiGenerateAction::assertPrompted(fn ($prompt) => ! str_contains($prompt->prompt, '## Reviewer message')
        && str_contains($prompt->prompt, 'Shorter\\n\\nBe formal.')
        && str_contains($prompt->agent->instructions(), 'formal tone'));

    expect($acme->refresh()->proposed)->toBe(['name' => 'Acme', 'description' => 'Firm'])
        ->and($acme->comments[0])->toMatchArray(['text' => 'Be formal.', 'scope' => 'all'])
        ->and($bolt->refresh()->draft_comment)->toBeNull()
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::count())->toBe(0);
});

it('keeps the overlay open when applying the message is refused, sending nothing', function () {
    [$page, $run] = openImportReview();
    $acme = stagedRow($run, 0);
    $acme->exclude();

    $page->callMountedAction([
        'reviewRunId' => $run->id,
        'reviewOperation' => 'refine_all',
        'reviewMessage' => 'Be formal.',
        'reviewRows' => [(string) $acme->id],
    ])
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: false)
        ->assertNotified((string) filament_solaris_trans('review.nothing_to_apply'))
        ->assertActionMounted(overlayMounted());

    AiGenerateAction::assertCalledTimes(1); // the staging call only
});

it('sends the run\'s files with comments made in the overlay', function () {
    actAsReviewer();
    AiGenerateAction::fakeEach([stagedImportResponse()]);
    $page = Livewire::test(ReviewGenerateComponent::class)->callAction('reviewFileImport', ['tone' => 'formal']);
    $run = SolarisBatchRun::sole();
    stagedRow($run, 0)->addDraftComment('Shorter');

    AiGenerateAction::fake(['records' => [], 'failed' => []]);

    relayReview($page, $run->id, 'refine')->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true);

    AiGenerateAction::assertPrompted(fn ($prompt) => $prompt->attachments->count() === 1
        && $prompt->attachments->first() instanceof StoredImage);
});

it('approves: writes the refined rows, closes the overlay and sends the completion notification', function () {
    [$page, $run] = openImportReview();
    $acme = stagedRow($run, 0);
    $acme->addDraftComment('Shorter');

    AiGenerateAction::fake(['records' => [['_row' => $acme->id, 'name' => 'Acme', 'description' => 'Firm']], 'failed' => []]);
    relayReview($page, $run->id, 'refine');

    relayReview($page, $run->id, 'commit')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true)
        ->assertSet('mountedActions', [])
        ->assertNotified();

    expect(SeedCategory::query()->orderBy('name')->pluck('description', 'name')->all())->toBe(['Acme' => 'Firm', 'Bolt' => 'Screws'])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->stagedRecords()->count())->toBe(0);
});

it('approves a run generated from scratch', function () {
    actAsReviewer();
    AiGenerateAction::fakeEach([[
        'records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A'], ['_index' => 1, 'name' => 'Bolt', 'description' => 'B']],
        'failed' => [],
    ]]);

    $page = Livewire::test(ReviewGenerateComponent::class)->callAction('reviewSeed');
    $run = SolarisBatchRun::sole();

    expect($run->status)->toBe(BatchRunStatus::Staged)->and(SeedCategory::count())->toBe(0);

    relayReview($page, $run->id, 'commit')->assertSet('mountedActions', []);

    expect(SeedCategory::query()->orderBy('name')->pluck('name')->all())->toBe(['Acme', 'Bolt'])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed);
});

it('discards: writes nothing and closes the overlay', function () {
    [$page, $run] = openImportReview();

    relayReview($page, $run->id, 'discard')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'discard', ok: true)
        ->assertNotified((string) filament_solaris_trans('review.notifications.discarded'))
        ->assertSet('mountedActions', []);

    expect(SeedCategory::count())->toBe(0)
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Discarded)
        ->and($run->stagedRecords()->count())->toBe(0);
});

it('keeps the overlay open when a refine is refused', function () {
    [$page, $run] = openImportReview();

    // No row comments: the generator refuses the turn.
    relayReview($page, $run->id, 'refine', 'Anything?')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: false)
        ->assertNotified((string) filament_solaris_trans('review.nothing_to_refine'))
        ->assertActionMounted(overlayMounted());

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
});

it('closing the overlay closes the action and leaves the run staged', function () {
    [$page, $run] = openImportReview();

    $page->call('unmountAction')->assertSet('mountedActions', []);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::count())->toBe(0);
});

// ── Binding: only this action's run, only its user ──────────────

it('lets no other user act on the review', function () {
    [$page, $run] = openImportReview();

    actAsReviewer(2);

    relayReview($page, $run->id, 'commit')
        ->assertNotDispatched(ReviewStagedRun::UPDATED);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::count())->toBe(0);
});

it('binds the overlay to its page: an action of the same name on another page cannot act on the run', function () {
    OtherReviewGenerateComponent::$handled = [];
    [$page, $run] = openImportReview();
    $arguments = $page->get('mountedActions.1.arguments');

    // Mounting the overlay there with this page's token is refused…
    Livewire::test(OtherReviewGenerateComponent::class)
        ->mountAction([
            TestAction::make('reviewImport'),
            TestAction::make(AiGenerateAction::REVIEW_ACTION)->arguments($arguments),
        ])
        ->assertActionNotMounted([TestAction::make('reviewImport'), TestAction::make(AiGenerateAction::REVIEW_ACTION)]);

    // …and so is a request sent through a stack set by hand on the client.
    $other = Livewire::test(OtherReviewGenerateComponent::class)
        ->set('mountedActions', [
            ['name' => 'reviewImport', 'arguments' => [], 'context' => [], 'data' => []],
            ['name' => AiGenerateAction::REVIEW_ACTION, 'arguments' => $arguments, 'context' => []],
        ]);

    relayReview($other, $run->id, 'commit')->assertNotDispatched(ReviewStagedRun::UPDATED);

    expect(OtherReviewGenerateComponent::$handled)->toBe([])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::count())->toBe(0);
});

it('refuses a token staged by another action on the same page', function () {
    [$page, $run] = openImportReview();
    $arguments = $page->get('mountedActions.1.arguments');

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction([
            TestAction::make('reviewImportCopy'),
            TestAction::make(AiGenerateAction::REVIEW_ACTION)->arguments($arguments),
        ])
        ->assertActionNotMounted([TestAction::make('reviewImportCopy'), TestAction::make(AiGenerateAction::REVIEW_ACTION)]);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
});

it('fails closed without an app key', function () {
    [$page, $run] = openImportReview();

    config()->set('app.key', '');

    // An open overlay can no longer act…
    relayReview($page, $run->id, 'commit')->assertNotDispatched(ReviewStagedRun::UPDATED);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::count())->toBe(0);

    // …and nothing is staged for review.
    $seed = Livewire::test(ReviewGenerateComponent::class);
    AiGenerateAction::fakeEach([stagedImportResponse()]);

    expect(fn () => $seed->callAction('reviewSeed'))
        ->toThrow(RuntimeException::class, 'needs an application key (app.key)');

    expect(SolarisBatchRun::count())->toBe(1);
    AiGenerateAction::assertNotCalled();
});

it('refuses to stage a review run without a signed-in user', function () {
    $seed = Livewire::test(ReviewGenerateComponent::class);
    AiGenerateAction::fakeEach([stagedImportResponse()]);

    expect(fn () => $seed->callAction('reviewSeed'))
        ->toThrow(RuntimeException::class, 'needs a signed-in user');

    expect(SolarisBatchRun::count())->toBe(0);
    AiGenerateAction::assertNotCalled();
});

it('does not load the source again on refine, approve or discard', function (string $finalOperation) {
    ReviewGenerateComponent::$sourceResolved = 0;
    actAsReviewer();
    AiGenerateAction::fakeEach([stagedImportResponse()]);

    $page = Livewire::test(ReviewGenerateComponent::class)->callAction('reviewCounted');
    $run = SolarisBatchRun::sole();
    $acme = stagedRow($run, 0);
    $acme->addDraftComment('Shorter');

    expect(ReviewGenerateComponent::$sourceResolved)->toBe(1);

    AiGenerateAction::fake(['records' => [['_row' => $acme->id, 'name' => 'Acme', 'description' => 'Firm']], 'failed' => []]);

    relayReview($page, $run->id, 'refine')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true);
    relayReview($page, $run->id, $finalOperation)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: $finalOperation, ok: true);

    expect(ReviewGenerateComponent::$sourceResolved)->toBe(1)
        ->and(SeedCategory::count())->toBe($finalOperation === 'commit' ? 2 : 0)
        ->and(SeedCategory::query()->where('name', 'Acme')->value('description'))->toBe($finalOperation === 'commit' ? 'Firm' : null);
})->with(['approve' => 'commit', 'discard' => 'discard']);

it('ignores a request for another run', function () {
    [$page, $run] = openImportReview();

    relayReview($page, 'another-run', 'commit')
        ->assertNotDispatched(ReviewStagedRun::UPDATED)
        ->assertActionMounted(overlayMounted());

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
});

it('refuses to mount the overlay for a run it did not stage', function (?string $token) {
    [, $run] = openImportReview();

    // The action is set on the stack by hand: mounting it would show the resume step for the staged run.
    $page = Livewire::test(ReviewGenerateComponent::class)
        ->set('mountedActions', [['name' => 'reviewImport', 'arguments' => [], 'context' => [], 'data' => []]])
        ->call('mountAction', AiGenerateAction::REVIEW_ACTION, array_filter(['runId' => $run->id, 'reviewToken' => $token]));

    $page->assertActionNotMounted(overlayMounted())
        ->assertActionMounted([TestAction::make('reviewImport')]);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
})->with([
    'no token' => [null],
    'forged token' => [str_repeat('0', 64)],
]);

it('mounts the overlay the same way with the run\'s own token (control for the refusal above)', function () {
    [$staged, $run] = openImportReview();

    Livewire::test(ReviewGenerateComponent::class)
        ->set('mountedActions', [['name' => 'reviewImport', 'arguments' => [], 'context' => [], 'data' => []]])
        ->call('mountAction', AiGenerateAction::REVIEW_ACTION, $staged->get('mountedActions.1.arguments'))
        ->assertActionMounted(overlayMounted())
        ->assertSet('mountedActions.1.arguments.runId', $run->id);
});

it('has no review action without ->withPreview()', function () {
    actAsReviewer();

    $page = Livewire::test(ReviewGenerateComponent::class);

    expect($page->instance()->getAction('plainImport')->getModalAction(AiGenerateAction::REVIEW_ACTION))->toBeNull()
        ->and($page->instance()->getAction('reviewImport')->getModalAction(AiGenerateAction::REVIEW_ACTION))->not->toBeNull();
});

// ── Rejected combinations ────────────────────────────────────────

// ->withPreview() with ->queued() stages on the queue since spec 60: AiGenerateActionQueuedReviewTest.

it('rejects ->withPreview() on the single-call path', function () {
    actAsReviewer();
    AiGenerateAction::fake(['a' => 'x']);

    expect(fn () => Livewire::test(ReviewGenerateComponent::class)->callAction('reviewSingleCall'))
        ->toThrow(InvalidArgumentException::class, '->withPreview() needs rows to review');

    AiGenerateAction::assertNotCalled();
});

// ── Closing the overlay: confirm an unfinished review ───────────

/** The overlay with its close confirmation mounted on top. */
function closeConfirmationMounted(): array
{
    return [...overlayMounted(), TestAction::make(AiGenerateAction::CLOSE_REVIEW_ACTION)];
}

it('replaces the overlay close button with its own close action', function () {
    [$page] = openImportReview();

    $overlay = $page->instance()->getMountedAction();

    expect($overlay->hasModalCloseButton())->toBeFalse()
        ->and(array_keys($overlay->getVisibleModalFooterActions()))->toContain(AiGenerateAction::CLOSE_REVIEW_ACTION);

    $page->assertMountedActionModalSeeHtml("mountAction('".AiGenerateAction::CLOSE_REVIEW_ACTION."')");
});

it('asks before closing a staged review, with its counts', function () {
    [$page, $run] = openImportReview();
    stagedRow($run, 0)->addDraftComment('Shorter');
    stagedRow($run, 1)->update(['status' => 'failed', 'reason' => 'nope']);

    $page->call('mountAction', AiGenerateAction::CLOSE_REVIEW_ACTION)
        ->assertActionMounted(closeConfirmationMounted())
        ->assertMountedActionModalSee([
            (string) filament_solaris_trans('review.close.heading'),
            (string) filament_solaris_trans('review.close.description', ['ready' => 1, 'failed' => 1, 'drafts' => 1]),
            (string) filament_solaris_trans('review.close.keep'),
            (string) filament_solaris_trans('review.close.discard'),
            (string) filament_solaris_trans('review.close.back'),
        ]);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
});

it('keeps the review for later: closes everything, the run stays staged', function () {
    [$page, $run] = openImportReview();

    $page->call('mountAction', AiGenerateAction::CLOSE_REVIEW_ACTION)
        ->callMountedAction()
        ->assertSet('mountedActions', []);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->count())->toBe(2)
        ->and(SeedCategory::count())->toBe(0);
});

it('discards the review from the close confirmation: nothing is written', function () {
    [$page, $run] = openImportReview();

    $page->call('mountAction', AiGenerateAction::CLOSE_REVIEW_ACTION)
        ->call('mountAction', AiGenerateAction::DISCARD_ON_CLOSE_ACTION)
        ->assertNotified((string) filament_solaris_trans('review.notifications.discarded'))
        ->assertSet('mountedActions', []);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Discarded)
        ->and($run->stagedRecords()->count())->toBe(0)
        ->and(SeedCategory::count())->toBe(0);
});

it('goes back to the review from the close confirmation', function () {
    [$page, $run] = openImportReview();

    $page->call('mountAction', AiGenerateAction::CLOSE_REVIEW_ACTION);

    // Back to review is the modal's cancel button: closing the modal closes the confirmation only.
    expect($page->instance()->getMountedAction()->getParentActionsToCancelOnClose())->toBeFalse();

    $page->call('unmountAction', false)
        ->assertActionMounted(overlayMounted());

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
});

it('closes without asking once the run is no longer staged', function () {
    [$page, $run] = openImportReview();

    // Approved in another tab, say.
    $run->update(['status' => BatchRunStatus::Completed]);

    $page->call('mountAction', AiGenerateAction::CLOSE_REVIEW_ACTION)
        ->assertSet('mountedActions', []);
});

it('refuses to discard from the close confirmation through a forged binding', function () {
    [$page, $run] = openImportReview();

    $page->set('mountedActions.1.arguments.reviewToken', str_repeat('0', 64));

    $page->call('mountAction', AiGenerateAction::CLOSE_REVIEW_ACTION)
        ->call('mountAction', AiGenerateAction::DISCARD_ON_CLOSE_ACTION);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->count())->toBe(2);
});

// ── Resuming an unfinished review before a new run ──────────────

/**
 * A Staged run as an earlier request left it: `$ready` ready and `$failed` failed rows.
 *
 * @param  array<string, mixed>  $attributes
 */
function unfinishedRun(array $attributes = [], int $ready = 2, int $failed = 0): SolarisBatchRun
{
    $run = SolarisBatchRun::query()->create([
        'action_name' => 'reviewImport',
        'user_id' => '1',
        'page' => ReviewGenerateComponent::class,
        'status' => BatchRunStatus::Staged,
        'total' => $ready + $failed,
        'meta' => ['userInput' => ['tone' => 'formal'], 'staging' => ['columns' => ['name', 'description'], 'turn' => 0]],
        ...$attributes,
    ]);

    foreach (range(0, $ready + $failed - 1) as $position) {
        $run->stagedRecords()->create([
            'position' => $position,
            'source' => ['name' => 'Row '.$position],
            'proposed' => ['name' => 'Row '.$position, 'description' => 'Proposed '.$position],
            'status' => $position < $ready ? 'ready' : 'failed',
            'reason' => $position < $ready ? null : 'incomplete',
        ]);
    }

    return $run;
}

function resumeStepMounted(string $action = 'reviewImport'): array
{
    return [TestAction::make($action), TestAction::make(AiGenerateAction::RESUME_ACTION)];
}

it('shows the unfinished reviews before the form', function () {
    actAsReviewer();
    $run = unfinishedRun(ready: 3, failed: 1);

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->assertActionMounted(resumeStepMounted())
        ->assertMountedActionModalSee([
            (string) filament_solaris_trans('review.unfinished.heading'),
            (string) filament_solaris_trans('review.unfinished.summary', ['total' => 4, 'ready' => 3, 'failed' => 1]),
            (string) filament_solaris_trans('review.unfinished.resume'),
            (string) filament_solaris_trans('review.unfinished.start_new'),
        ])
        // Resume and Discard mount as nested actions of the step, with the run id as argument.
        ->assertMountedActionModalSeeHtml([
            "mountAction('".AiGenerateAction::RESUME_RUN_ACTION."'",
            "mountAction('".AiGenerateAction::DISCARD_RUN_ACTION."'",
            $run->id,
        ]);
});

it('lists only the signed-in user\'s staged runs of this action on this page', function (array $attributes) {
    actAsReviewer();
    unfinishedRun($attributes);

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->assertActionMounted([TestAction::make('reviewImport')])
        ->assertActionNotMounted(resumeStepMounted());
})->with([
    'another user' => [['user_id' => '2']],
    'another action' => [['action_name' => 'reviewImportCopy']],
    'another page' => [['page' => OtherReviewGenerateComponent::class]],
    'approved' => [['status' => BatchRunStatus::Completed]],
    'discarded' => [['status' => BatchRunStatus::Discarded]],
]);

it('lists the newest five runs and how many more there are', function () {
    actAsReviewer();

    $runs = collect(range(1, 7))->map(function (int $i): SolarisBatchRun {
        $run = unfinishedRun(ready: 1);
        $run->forceFill(['created_at' => now()->subHours(10 - $i)])->saveQuietly();

        return $run;
    });

    $page = Livewire::test(ReviewGenerateComponent::class)->mountAction('reviewImport');

    $page->assertMountedActionModalSee((string) filament_solaris_trans('review.unfinished.more', ['count' => 2]));

    foreach ($runs->slice(2) as $shown) {
        $page->assertMountedActionModalSeeHtml($shown->id);
    }

    foreach ($runs->take(2) as $hidden) {
        $page->assertMountedActionModalDontSeeHtml($hidden->id);
    }
});

it('shows no step without unfinished runs', function () {
    actAsReviewer();

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->assertActionMounted([TestAction::make('reviewImport')])
        ->assertActionNotMounted(resumeStepMounted());
});

it('shows no step without ->withPreview()', function () {
    actAsReviewer();
    unfinishedRun(['action_name' => 'plainImport']);
    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A']], 'failed' => []]]);

    $page = Livewire::test(ReviewGenerateComponent::class);

    expect($page->instance()->getAction('plainImport')->getModalAction(AiGenerateAction::RESUME_ACTION))->toBeNull();

    $page->callAction('plainImport')->assertSet('mountedActions', []);

    expect(SeedCategory::count())->toBe(1);
});

it('resumes a run: opens its review, bound like a fresh one, and approves it', function () {
    actAsReviewer();
    $run = unfinishedRun();

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertActionMounted(overlayMounted())
        ->assertSet('mountedActions.1.arguments.runId', $run->id)
        ->assertMountedActionModalSee(['Proposed 0', 'Proposed 1']);

    AiGenerateAction::assertNotCalled();

    relayReview($page, $run->id, 'commit')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true)
        ->assertSet('mountedActions', []);

    expect(SeedCategory::query()->orderBy('name')->pluck('description', 'name')->all())->toBe(['Row 0' => 'Proposed 0', 'Row 1' => 'Proposed 1'])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed);
});

it('resumes from an action without a form', function () {
    actAsReviewer();
    $run = unfinishedRun(['action_name' => 'reviewSeed']);

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewSeed')
        ->assertActionMounted(resumeStepMounted('reviewSeed'))
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertActionMounted([TestAction::make('reviewSeed'), TestAction::make(AiGenerateAction::REVIEW_ACTION)])
        ->assertSet('mountedActions.1.arguments.runId', $run->id);

    AiGenerateAction::assertNotCalled();
});

it('refuses to resume a run id crafted by the client', function (array $attributes) {
    actAsReviewer();
    unfinishedRun();
    $foreign = unfinishedRun($attributes);

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $foreign->id])
        ->assertActionMounted(resumeStepMounted())
        ->assertActionNotMounted(overlayMounted());

    expect(collect($page->get('mountedActions'))->pluck('arguments.reviewToken')->filter()->all())->toBe([])
        ->and($foreign->refresh()->status)->toBe($attributes['status'] ?? BatchRunStatus::Staged);
})->with([
    'another user' => [['user_id' => '2']],
    'another action' => [['action_name' => 'reviewImportCopy']],
    'another page' => [['page' => OtherReviewGenerateComponent::class]],
    'not staged' => [['status' => BatchRunStatus::Completed]],
]);

it('neither lists nor resumes a run its stager may not review', function () {
    actAsReviewer();
    // Staged with a configurator whose config cannot be read: refused to everyone (it would 403).
    $run = unfinishedRun(['meta' => ['userInput' => [], 'staging' => ['columns' => ['name', 'description'], 'turn' => 0], 'review' => ['configurator' => RecordingStagedRunConfigurator::class, 'restore' => [], 'blockers' => [], 'config' => null]]]);

    expect($run->canReview(auth()->user()))->toBeFalse();

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->assertActionMounted([TestAction::make('reviewImport')])
        ->assertActionNotMounted(resumeStepMounted())
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertActionNotMounted(overlayMounted());

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
});

it('discards a run from the list and keeps the step open', function () {
    actAsReviewer();
    $kept = unfinishedRun();
    $discarded = unfinishedRun();

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->call('mountAction', AiGenerateAction::DISCARD_RUN_ACTION, ['runId' => $discarded->id])
        ->callMountedAction()
        ->assertNotified((string) filament_solaris_trans('review.notifications.discarded'))
        ->assertActionMounted(resumeStepMounted())
        ->assertMountedActionModalDontSeeHtml($discarded->id)
        ->assertMountedActionModalSeeHtml($kept->id);

    expect($discarded->refresh()->status)->toBe(BatchRunStatus::Discarded)
        ->and($discarded->stagedRecords()->count())->toBe(0)
        ->and($kept->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::count())->toBe(0);
});

it('refuses to discard a run id crafted by the client', function () {
    actAsReviewer();
    unfinishedRun();
    $foreign = unfinishedRun(['user_id' => '2']);

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->call('mountAction', AiGenerateAction::DISCARD_RUN_ACTION, ['runId' => $foreign->id])
        ->callMountedAction();

    expect($foreign->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($foreign->stagedRecords()->count())->toBe(2);
});

it('starts a new run anyway: the form, then normal staging', function () {
    actAsReviewer();
    $old = unfinishedRun();
    AiGenerateAction::fakeEach([stagedImportResponse()]);

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->callMountedAction()
        ->assertActionMounted([TestAction::make('reviewImport')])
        ->assertActionNotMounted(resumeStepMounted());

    AiGenerateAction::assertNotCalled();

    $page->fillForm(['tone' => 'formal'])->callMountedAction();

    $new = SolarisBatchRun::query()->whereKeyNot($old->id)->sole();

    $page->assertActionMounted(overlayMounted())
        ->assertSet('mountedActions.1.arguments.runId', $new->id);

    expect($new->status)->toBe(BatchRunStatus::Staged)
        ->and($new->meta['userInput'])->toBe(['tone' => 'formal'])
        ->and($old->refresh()->status)->toBe(BatchRunStatus::Staged);
});

it('starts a new run anyway from an action without a form', function () {
    actAsReviewer();
    $old = unfinishedRun(['action_name' => 'reviewSeed']);
    AiGenerateAction::fakeEach([[
        'records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A'], ['_index' => 1, 'name' => 'Bolt', 'description' => 'B']],
        'failed' => [],
    ]]);

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewSeed')
        ->assertActionMounted(resumeStepMounted('reviewSeed'))
        ->callMountedAction();

    $new = SolarisBatchRun::query()->whereKeyNot($old->id)->sole();

    $page->assertActionMounted([TestAction::make('reviewSeed'), TestAction::make(AiGenerateAction::REVIEW_ACTION)])
        ->assertSet('mountedActions.1.arguments.runId', $new->id);

    relayReview($page, $new->id, 'commit')->assertSet('mountedActions', []);

    expect(SeedCategory::query()->orderBy('name')->pluck('name')->all())->toBe(['Acme', 'Bolt']);
});

it('closes the action when the step is closed', function () {
    actAsReviewer();
    unfinishedRun();

    $page = Livewire::test(ReviewGenerateComponent::class)->mountAction('reviewImport');

    expect($page->instance()->getMountedAction()->getParentActionsToCancelOnClose())->toBeTrue();

    $page->call('unmountAction', true)->assertSet('mountedActions', []);
});

it('starts a new run without the step\'s marker on the action', function () {
    actAsReviewer();
    unfinishedRun();

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->assertSet('mountedActions.0.arguments.solarisResumeStep', true)
        ->callMountedAction()
        ->assertActionMounted([TestAction::make('reviewImport')])
        ->assertSet('mountedActions.0.arguments', []);
});

it('resumes a run in the same laravel/ai conversation', function () {
    [$page, $run] = openImportReview();
    $acme = stagedRow($run, 0);
    $acme->addDraftComment('Shorter');

    AiGenerateAction::fake(['records' => [['_row' => $acme->id, 'name' => 'Acme', 'description' => 'Firm']], 'failed' => []]);
    relayReview($page, $run->id, 'refine')->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true);

    $conversationId = $run->refresh()->conversation_id;
    expect($conversationId)->not->toBeNull();

    // Kept for later; later the action is clicked again and the run resumed.
    $acme->refresh()->addDraftComment('Even shorter');
    $resumed = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertActionMounted(overlayMounted());

    AiGenerateAction::fake(['records' => [['_row' => $acme->id, 'name' => 'Acme', 'description' => 'Co']], 'failed' => []]);
    relayReview($resumed, $run->id, 'refine')->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true);

    expect($run->refresh()->conversation_id)->toBe($conversationId)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count())->toBe(4)
        ->and($acme->refresh()->proposed['description'])->toBe('Co');
});

it('does not reopen a run when the action was reconfigured since', function (string $action, string $message) {
    actAsReviewer();
    $run = unfinishedRun(['action_name' => $action]);
    AiGenerateAction::fake(['a' => 'x']);

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction($action)
        ->assertActionMounted(resumeStepMounted($action));

    expect(fn () => $page->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id]))
        ->toThrow(InvalidArgumentException::class, $message);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
})->with([
    'single call' => ['reviewSingleCall', '->withPreview() needs rows to review'],
]);

// ── Record-scoped (per-row) actions ─────────────────────────────

/**
 * Stage a run with the per-row action on `$record`'s row.
 *
 * @return array{0: Testable, 1: SolarisBatchRun}
 */
function stageRowReview(SeedCategory $record): array
{
    AiGenerateAction::fakeEach([[
        'records' => [['_index' => 0, 'name' => $record->name.' child', 'description' => 'Child of '.$record->name]],
        'failed' => [],
    ]]);

    $before = SolarisBatchRun::query()->pluck('id')->all();

    $page = Livewire::test(ReviewRowGenerateComponent::class)
        ->callAction(TestAction::make('reviewRow')->table($record));

    return [$page, SolarisBatchRun::query()->whereKeyNot($before)->sole()];
}

it('binds a per-row review to its record: another row neither lists, resumes nor approves it', function () {
    ReviewRowGenerateComponent::$handled = [];
    actAsReviewer();
    $alpha = SeedCategory::query()->create(['name' => 'Alpha']);
    $beta = SeedCategory::query()->create(['name' => 'Beta']);

    [$staged, $run] = stageRowReview($alpha);
    $staged->assertActionMounted([TestAction::make('reviewRow')->table($alpha), TestAction::make(AiGenerateAction::REVIEW_ACTION)]);
    $alphaArguments = $staged->get('mountedActions.1.arguments');

    // Beta's row: no step, the form-less action stages its own run straight away.
    [$onBeta, $betaRun] = stageRowReview($beta);
    $onBeta->assertActionNotMounted([TestAction::make('reviewRow')->table($beta), TestAction::make(AiGenerateAction::RESUME_ACTION)])
        ->assertSet('mountedActions.1.arguments.runId', $betaRun->id);

    $betaEntry = $onBeta->get('mountedActions.0');

    // A resume of Alpha's run crafted on Beta's row is refused.
    $crafted = Livewire::test(ReviewRowGenerateComponent::class)
        ->set('mountedActions', [
            [...$betaEntry, 'arguments' => ['solarisResumeStep' => true]],
            ['name' => AiGenerateAction::RESUME_ACTION, 'arguments' => [], 'context' => []],
        ])
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertSet('mountedActions.1.name', AiGenerateAction::RESUME_ACTION);

    expect(collect($crafted->get('mountedActions'))->pluck('arguments.reviewToken')->filter()->all())->toBe([]);

    // Alpha's overlay token does not mount on Beta's row…
    Livewire::test(ReviewRowGenerateComponent::class)
        ->set('mountedActions', [$betaEntry])
        ->call('mountAction', AiGenerateAction::REVIEW_ACTION, $alphaArguments)
        ->assertSet('mountedActions', [$betaEntry]);

    // …and a request through a stack set by hand on Beta's row cannot approve it.
    $forged = Livewire::test(ReviewRowGenerateComponent::class)
        ->set('mountedActions', [$betaEntry, ['name' => AiGenerateAction::REVIEW_ACTION, 'arguments' => $alphaArguments, 'context' => []]]);

    relayReview($forged, $run->id, 'commit')->assertNotDispatched(ReviewStagedRun::UPDATED);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(ReviewRowGenerateComponent::$handled)->toBe([]);

    // Alpha's row lists it and resumes it, and approving it there writes it.
    $onAlpha = Livewire::test(ReviewRowGenerateComponent::class)
        ->mountAction(TestAction::make('reviewRow')->table($alpha))
        ->assertActionMounted([TestAction::make('reviewRow')->table($alpha), TestAction::make(AiGenerateAction::RESUME_ACTION)])
        ->assertMountedActionModalSeeHtml($run->id)
        ->assertMountedActionModalDontSeeHtml($betaRun->id)
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertSet('mountedActions.1.arguments.runId', $run->id);

    relayReview($onAlpha, $run->id, 'commit')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(ReviewRowGenerateComponent::$handled)->toHaveCount(1)
        ->and(ReviewRowGenerateComponent::$handled[0]->output['name'])->toBe('Alpha child');
});

it('keeps a header action\'s runs unbound to any record', function () {
    [, $run] = openImportReview();

    expect($run->meta)->not->toHaveKey('review_record');

    Livewire::test(ReviewGenerateComponent::class)
        ->mountAction('reviewImport')
        ->assertActionMounted(resumeStepMounted())
        ->assertMountedActionModalSeeHtml($run->id);
});

it('binds a header action\'s review to the owner record of a relation-manager-like page', function () {
    OwnedReviewGenerateComponent::$handled = [];
    actAsReviewer();
    $alpha = SeedCategory::query()->create(['name' => 'Alpha']);
    $beta = SeedCategory::query()->create(['name' => 'Beta']);
    $owned = [TestAction::make('reviewOwned'), TestAction::make(AiGenerateAction::REVIEW_ACTION)];

    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Alpha child', 'description' => 'A']], 'failed' => []]]);
    $staged = Livewire::test(OwnedReviewGenerateComponent::class, ['ownerId' => $alpha->id])
        ->callAction('reviewOwned')
        ->assertActionMounted($owned);
    $run = SolarisBatchRun::sole();
    $alphaArguments = $staged->get('mountedActions.1.arguments');

    // Under Beta: no step — the form-less action stages its own run straight away.
    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Beta child', 'description' => 'B']], 'failed' => []]]);
    $onBeta = Livewire::test(OwnedReviewGenerateComponent::class, ['ownerId' => $beta->id])
        ->callAction('reviewOwned')
        ->assertActionNotMounted([TestAction::make('reviewOwned'), TestAction::make(AiGenerateAction::RESUME_ACTION)]);
    $betaRun = SolarisBatchRun::query()->whereKeyNot($run->id)->sole();
    $onBeta->assertSet('mountedActions.1.arguments.runId', $betaRun->id);

    // A crafted resume of Alpha's run under Beta is refused…
    $crafted = Livewire::test(OwnedReviewGenerateComponent::class, ['ownerId' => $beta->id])
        ->set('mountedActions', [
            ['name' => 'reviewOwned', 'arguments' => ['solarisResumeStep' => true], 'context' => [], 'data' => []],
            ['name' => AiGenerateAction::RESUME_ACTION, 'arguments' => [], 'context' => []],
        ])
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertSet('mountedActions.1.name', AiGenerateAction::RESUME_ACTION);

    expect(collect($crafted->get('mountedActions'))->pluck('arguments.reviewToken')->filter()->all())->toBe([]);

    // …Alpha's token does not mount under Beta, and cannot approve through a hand-set stack.
    Livewire::test(OwnedReviewGenerateComponent::class, ['ownerId' => $beta->id])
        ->set('mountedActions', [['name' => 'reviewOwned', 'arguments' => [], 'context' => [], 'data' => []]])
        ->call('mountAction', AiGenerateAction::REVIEW_ACTION, $alphaArguments)
        ->assertActionNotMounted($owned);

    $forged = Livewire::test(OwnedReviewGenerateComponent::class, ['ownerId' => $beta->id])
        ->set('mountedActions', [
            ['name' => 'reviewOwned', 'arguments' => [], 'context' => [], 'data' => []],
            ['name' => AiGenerateAction::REVIEW_ACTION, 'arguments' => $alphaArguments, 'context' => []],
        ]);

    relayReview($forged, $run->id, 'commit')->assertNotDispatched(ReviewStagedRun::UPDATED);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(OwnedReviewGenerateComponent::$handled)->toBe([]);

    // Under Alpha it is listed (Beta's is not), resumed and approved.
    $onAlpha = Livewire::test(OwnedReviewGenerateComponent::class, ['ownerId' => $alpha->id])
        ->mountAction('reviewOwned')
        ->assertActionMounted([TestAction::make('reviewOwned'), TestAction::make(AiGenerateAction::RESUME_ACTION)])
        ->assertMountedActionModalSeeHtml($run->id)
        ->assertMountedActionModalDontSeeHtml($betaRun->id)
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertActionMounted($owned);

    relayReview($onAlpha, $run->id, 'commit')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(OwnedReviewGenerateComponent::$handled)->toHaveCount(1)
        ->and(OwnedReviewGenerateComponent::$handled[0]->output['name'])->toBe('Alpha child');
});

it('stages a review run with field metadata as plain values (spec 61)', function () {
    actAsReviewer();
    AiGenerateAction::fakeEach([[
        'records' => [
            ['_index' => 0, 'name' => ['value' => 'Acme', 'evidence' => 'verbatim'], 'description' => ['value' => 'A company', 'evidence' => 'derived']],
            ['_index' => 1, 'name' => ['value' => 'Bolt', 'evidence' => 'verbatim'], 'description' => null],
        ],
        'failed' => [],
    ]]);

    Livewire::test(ReviewGenerateComponent::class)->callAction('reviewMetadataImport', ['tone' => 'formal']);

    $run = SolarisBatchRun::sole();

    expect(stagedRow($run, 0)->proposed)->toBe(['name' => 'Acme', 'description' => 'A company'])
        ->and(stagedRow($run, 1)->proposed)->toBe(['name' => 'Bolt', 'description' => null]);
});
