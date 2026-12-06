<?php

use Filament\Actions\Testing\TestAction;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\OtherReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewGenerateComponent;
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
        // Only an explicit close (or approve / discard) ends the overlay.
        ->and($overlay->isModalClosedByClickingAway())->toBeFalse()
        ->and($overlay->isModalClosedByEscaping())->toBeFalse();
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

it('refuses to mount the overlay for a run it did not stage', function (Closure $arguments) {
    [, $run] = openImportReview();

    $page = Livewire::test(ReviewGenerateComponent::class)
        ->mountAction([
            TestAction::make('reviewImport'),
            TestAction::make(AiGenerateAction::REVIEW_ACTION)->arguments($arguments($run)),
        ]);

    $page->assertActionNotMounted(overlayMounted());

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged);
})->with([
    'no token' => [fn () => fn (SolarisBatchRun $run) => ['runId' => $run->id]],
    'forged token' => [fn () => fn (SolarisBatchRun $run) => ['runId' => $run->id, 'reviewToken' => str_repeat('0', 64)]],
]);

it('has no review action without ->withPreview()', function () {
    actAsReviewer();

    $page = Livewire::test(ReviewGenerateComponent::class);

    expect($page->instance()->getAction('plainImport')->getModalAction(AiGenerateAction::REVIEW_ACTION))->toBeNull()
        ->and($page->instance()->getAction('reviewImport')->getModalAction(AiGenerateAction::REVIEW_ACTION))->not->toBeNull();
});

// ── Rejected combinations ────────────────────────────────────────

it('rejects ->withPreview() with ->queued()', function (string $action) {
    actAsReviewer();
    AiGenerateAction::fakeEach([stagedImportResponse()]);

    expect(fn () => Livewire::test(ReviewGenerateComponent::class)->callAction($action))
        ->toThrow(InvalidArgumentException::class, '->withPreview() cannot be combined with ->queued()');

    expect(SolarisBatchRun::count())->toBe(0);
    AiGenerateAction::assertNotCalled();
})->with(['queued' => 'reviewQueued', 'closure-gated queued' => 'reviewQueuedClosure']);

it('rejects ->withPreview() on the single-call path', function () {
    actAsReviewer();
    AiGenerateAction::fake(['a' => 'x']);

    expect(fn () => Livewire::test(ReviewGenerateComponent::class)->callAction('reviewSingleCall'))
        ->toThrow(InvalidArgumentException::class, '->withPreview() needs rows to review');

    AiGenerateAction::assertNotCalled();
});
