<?php

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
use Statikbe\FilamentSolaris\Filament\Pages\Reviews;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\CommitStagedChunkJob;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\BatchReportFormat;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Concerns\WithReviewsPanel;
use Statikbe\FilamentSolaris\Tests\Fixtures\AllowListStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

uses(WithReviewsPanel::class);

beforeEach(function () {
    Sleep::fake();
    AllowListStagedRunConfigurator::reset();
    RecordingStagedRunConfigurator::reset();
    StagedRunReviewUrl::resolveUsing(null);

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });

    $laravel = dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations';
    if (! Schema::hasTable('job_batches')) {
        foreach (glob($laravel.'/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
    Schema::dropIfExists('users');
    foreach (glob($laravel.'/*_create_users_table.php') as $file) {
        (include $file)->up();
    }
    if (! Schema::hasTable('notifications')) {
        foreach (glob($laravel.'/notifications/*_create_notifications_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);

    Filament::setCurrentPanel(Filament::getPanel('reviews'));
});

afterEach(function () {
    AiGeneratorFake::reset();
    AllowListStagedRunConfigurator::reset();
    RecordingStagedRunConfigurator::reset();
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function rpUser(int $id): NotifiableUser
{
    return NotifiableUser::query()->find($id)
        ?? NotifiableUser::create(['id' => $id, 'name' => "User {$id}", 'email' => "user{$id}@x.test", 'password' => 'x']);
}

function rpSignIn(int $id): NotifiableUser
{
    $user = rpUser($id);
    test()->actingAs($user);

    return $user;
}

function rpGenerator(?NotifiableUser $stager, ?string $configurator = null): AiGenerator
{
    $generator = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->perCall(10))
        ->resultsTo(Create::records());

    if ($stager !== null) {
        $generator->forUser($stager);
    }

    return $configurator === null ? $generator : $generator->reviewUsing($configurator);
}

/** Stage two rows (A, B) inline for `$stager` — or headless, without a user. */
function rpStage(?NotifiableUser $stager, ?string $configurator = null): SolarisBatchRun
{
    $previous = auth()->user();
    auth()->logout();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);

    $run = rpGenerator($stager, $configurator)->stageInline();

    AiGeneratorFake::reset();

    if ($previous !== null) {
        test()->actingAs($previous);
    }

    return $run->fresh();
}

/** Stage two rows (A, B) on the (sync) queue for `$stager`. */
function rpStageQueued(NotifiableUser $stager): SolarisBatchRun
{
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);

    $run = rpGenerator($stager)->stageQueued();

    AiGeneratorFake::reset();

    return $run->fresh();
}

function rpRow(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

function rpPage(SolarisBatchRun $run): Testable
{
    return Livewire::test(ReviewRun::class, ['run' => $run->id]);
}

// ── Registration ─────────────────────────────────────────────────

it('registers no review pages unless the plugin enables them', function () {
    expect(FilamentSolarisPlugin::make()->hasReviews())->toBeFalse()
        ->and(Panel::make()->id('plain')->plugin(FilamentSolarisPlugin::make())->getPages())
        ->not->toContain(Reviews::class)
        ->not->toContain(ReviewRun::class)
        ->and(Panel::make()->id('enabled')->plugin(FilamentSolarisPlugin::make()->reviews())->getPages())
        ->toContain(Reviews::class, ReviewRun::class)
        ->and(Panel::make()->id('disabled')->plugin(FilamentSolarisPlugin::make()->reviews()->reviews(false))->getPages())
        ->not->toContain(Reviews::class);

    // The admin panel (no ->reviews()) has no routes for them; the reviews panel has.
    expect(Route::has('filament.admin.pages.solaris-reviews'))->toBeFalse()
        ->and(Route::has('filament.admin.pages.solaris-reviews.review'))->toBeFalse()
        ->and(Route::has('filament.reviews.pages.solaris-reviews'))->toBeTrue()
        ->and(Route::has('filament.reviews.pages.solaris-reviews.review'))->toBeTrue();
});

it('registers the index with the configured navigation, and the review page without navigation', function () {
    rpSignIn(1);

    expect(Reviews::shouldRegisterNavigation())->toBeTrue()
        ->and(Reviews::getNavigationLabel())->toBe('Checks')
        ->and(Reviews::getNavigationGroup())->toBe('AI')
        ->and(Reviews::getNavigationIcon())->toBe(Heroicon::OutlinedBeaker)
        ->and(Reviews::getNavigationSort())->toBe(7)
        ->and(ReviewRun::shouldRegisterNavigation())->toBeFalse()
        ->and(Reviews::getUrl())->toBe(url('/reviews/solaris-reviews'))
        ->and(ReviewRun::getUrl(['run' => 'abc']))->toBe(url('/reviews/solaris-reviews/abc'));

    $items = collect(Filament::getCurrentPanel()->getNavigation())
        ->flatMap(fn ($group) => collect($group->getItems())->map(fn ($item) => [$group->getLabel(), $item->getLabel()]))
        ->all();
    expect($items)->toContain(['AI', 'Checks']);

    // Defaults.
    $plugin = FilamentSolarisPlugin::make();
    expect($plugin->getReviewsNavigationLabel())->toBe('Reviews')
        ->and($plugin->getReviewsNavigationGroup())->toBeNull()
        ->and($plugin->getReviewsNavigationIcon())->toBe(Heroicon::OutlinedClipboardDocumentCheck)
        ->and($plugin->getReviewsNavigationSort())->toBeNull()
        ->and($plugin->isReviewsNavigationVisible())->toBeTrue();

    // Hidden from the navigation, but still reachable.
    FilamentSolarisPlugin::current()->reviewsNavigationVisible(fn (): bool => false);
    expect(Reviews::shouldRegisterNavigation())->toBeFalse()
        ->and(Reviews::canAccess())->toBeTrue();

    // The plugin's visibility gate closes the pages too.
    FilamentSolarisPlugin::current()->reviewsNavigationVisible()->visible(false);
    expect(Reviews::canAccess())->toBeFalse()
        ->and(ReviewRun::canAccess())->toBeFalse()
        ->and(Reviews::shouldRegisterNavigation())->toBeFalse();
});

it('is closed to guests', function () {
    Livewire::test(Reviews::class)->assertForbidden();
});

// ── Index ────────────────────────────────────────────────────────

it('lists only the runs the signed-in user may review', function () {
    $me = rpUser(1);
    $colleague = rpUser(2);
    AllowListStagedRunConfigurator::$allowed = ['1'];

    $own = rpStage($me);
    $ownStaging = rpStage($me);
    $ownStaging->update(['status' => BatchRunStatus::Staging]);
    $ownWriting = rpStage($me);
    $ownWriting->update(['status' => BatchRunStatus::Processing, 'meta' => [...$ownWriting->meta, 'staging' => [...$ownWriting->meta['staging'], 'committing' => true]]]);
    $colleagueAllowed = rpStage($colleague, AllowListStagedRunConfigurator::class);
    $ownerlessAllowed = rpStage(null, AllowListStagedRunConfigurator::class);

    $colleaguePlain = rpStage($colleague);
    $ownerlessPlain = rpStage(null);
    $ownRefused = rpStage($me, RecordingStagedRunConfigurator::class);
    $tampered = rpStage($colleague);
    $tampered->update(['meta' => [...$tampered->meta, 'review' => [...$tampered->meta['review'], 'configurator' => AllowListStagedRunConfigurator::class]]]);
    $ownProcessing = rpStage($me);
    $ownProcessing->update(['status' => BatchRunStatus::Processing]);
    $ownCompleted = rpStage($me);
    $ownCompleted->update(['status' => BatchRunStatus::Completed]);
    $ownDiscarded = rpStage($me);
    $ownDiscarded->update(['status' => BatchRunStatus::Discarded]);

    rpSignIn(1);

    $index = Livewire::test(Reviews::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$own, $ownStaging, $ownWriting, $colleagueAllowed, $ownerlessAllowed])
        ->assertCanNotSeeTableRecords([$colleaguePlain, $ownerlessPlain, $ownRefused, $tampered, $ownProcessing, $ownCompleted, $ownDiscarded])
        ->assertTableColumnFormattedStateSet('status', 'Awaiting review', $own)
        ->assertTableColumnFormattedStateSet('status', 'Preparing…', $ownStaging)
        ->assertTableColumnFormattedStateSet('status', 'Writing…', $ownWriting)
        ->assertTableColumnStateSet('user_id', 'User 2', $colleagueAllowed)
        ->assertTableColumnStateSet('user_id', null, $ownerlessAllowed)
        ->assertTableColumnStateSet('ready_count', 2, $own)
        ->assertTableColumnStateSet('failed_count', 0, $own)
        ->assertTableColumnFormattedStateSet('action_name', 'Ai Generator', $own);

    expect($index->instance()->getTable()->getRecordUrl($colleagueAllowed))
        ->toBe(url('/reviews/solaris-reviews/'.$colleagueAllowed->id));

    // The colleague sees their own plain run, not the ones the configurator refuses them or the tampered one.
    rpSignIn(2);

    Livewire::test(Reviews::class)
        ->assertCanSeeTableRecords([$colleaguePlain])
        ->assertCanNotSeeTableRecords([$own, $colleagueAllowed, $ownerlessAllowed, $tampered, $ownerlessPlain]);
});

it('leaves out staged runs the page cannot rebuild', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'restore' => ['a closure sanitizer']]]]);

    Livewire::test(Reviews::class)->assertCanNotSeeTableRecords([$run]);

    rpPage($run)->assertSee('This review can only be continued from the action that started it');
});

// ── Review page: access ──────────────────────────────────────────

it('refuses the review page to users the run policy refuses', function (SolarisBatchRun $run, ?int $actingId) {
    AllowListStagedRunConfigurator::$allowed = ['1'];

    if ($actingId !== null) {
        rpSignIn($actingId);
    }

    rpPage($run)->assertForbidden();
})->with([
    'a colleague, without a configurator' => [fn () => rpStage(rpUser(2)), 1],
    'a user the configurator refuses' => [fn () => rpStage(rpUser(1), AllowListStagedRunConfigurator::class), 3],
    'the stager, when the configurator refuses them' => [fn () => rpStage(rpUser(2), AllowListStagedRunConfigurator::class), 2],
    'a run without a user and no configurator' => [fn () => rpStage(null), 1],
    'a tampered configurator hint' => [function () {
        $run = rpStage(rpUser(2));
        $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'configurator' => AllowListStagedRunConfigurator::class]]]);

        return $run;
    }, 1],
    'a guest' => [fn () => rpStage(rpUser(1)), null],
]);

it('returns 404 for a run that does not exist', function () {
    rpSignIn(1);

    Livewire::test(ReviewRun::class, ['run' => '00000000-0000-0000-0000-000000000000'])->assertNotFound();
});

it('opens the review for a colleague the configurator allows, also on a run without a user', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = rpStage(rpUser(1), AllowListStagedRunConfigurator::class);
    $ownerless = rpStage(null, AllowListStagedRunConfigurator::class);

    rpSignIn(2);

    rpPage($run)
        ->assertOk()
        ->assertSet('runId', $run->id)
        ->assertSet('stagedReviewRunId', $run->id)
        ->assertSeeHtml('data-state="review"')
        ->assertSeeLivewire(ReviewStagedRun::class)
        ->assertSee('Review: Ai Generator');

    rpPage($ownerless)->assertOk()->assertSeeHtml('data-state="review"');
});

it('binds the page to the run and to the user who opened it', function () {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = rpStage(rpUser(1), AllowListStagedRunConfigurator::class);
    $other = rpStage(rpUser(1), AllowListStagedRunConfigurator::class);

    rpSignIn(1);
    $page = rpPage($run);

    expect(fn () => $page->set('runId', $other->id))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $page->set('reviewerId', '2'))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $page->set('stagedReviewRunId', $other->id))->toThrow(CannotUpdateLockedPropertyException::class);

    // Another (allowed) user cannot continue the page the first one opened.
    rpSignIn(2);
    $page->call('$refresh')->assertForbidden();
});

it('ignores review requests for another run', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);
    $other = rpStage($me);

    rpPage($run)
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $other->id, operation: 'discard', message: null)
        ->assertNotDispatched(ReviewStagedRun::UPDATED);

    expect($other->fresh()->status)->toBe(BatchRunStatus::Staged);
});

// ── Review page: refine, approve, discard ────────────────────────

it('refines, then approves from the page, rebuilding the generator from the run', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = rpStage(rpUser(1), AllowListStagedRunConfigurator::class);
    rpSignIn(2);

    $row = rpRow($run, 0);
    $row->addDraftComment('Make it longer');

    AiGenerator::fake(['records' => [['_row' => $row->id, 'name' => 'Alpha']], 'failed' => []]);

    $page = rpPage($run)
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine', message: 'Be precise.')
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true)
        ->assertNotified('The AI revised the commented rows.');

    AiGenerator::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Be precise.'));
    expect($row->fresh()->proposed)->toBe(['name' => 'Alpha']);

    $page->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true)
        ->assertSeeHtml('data-state="completed"')
        ->assertSee('Approved and written')
        ->assertSee('Back to the reviews');

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['Alpha', 'B'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed);
});

it('discards from the page and shows the review closed', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);

    rpPage($run)
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null)
        ->assertNotified('Review discarded. Nothing was written.')
        ->assertSeeHtml('data-state="closed"')
        ->assertSee('This review is closed (status: discarded).')
        ->assertSee('Back to the reviews');

    expect($run->fresh()->status)->toBe(BatchRunStatus::Discarded)
        ->and(SeedCategory::query()->count())->toBe(0);
});

it('shows writing while a queued approve runs, then the written result', function () {
    $me = rpSignIn(1);
    $run = rpStageQueued($me);

    expect($run->status)->toBe(BatchRunStatus::Staged);

    Bus::fake();

    $page = rpPage($run)
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true)
        ->assertNotified('Approved. The rows are being written; you will be notified when it is done.')
        ->assertSeeHtml('data-state="writing"')
        ->assertSeeHtml('wire:poll.5s')
        ->assertSee('Writing…');

    Bus::assertBatched(fn ($batch) => $batch->jobs->first() instanceof CommitStagedChunkJob);
    expect($run->fresh()->status)->toBe(BatchRunStatus::Processing);

    // The worker finished meanwhile: the next poll shows the result.
    $run->fresh()->markCompleted();

    $page->call('$refresh')
        ->assertSeeHtml('data-state="completed"')
        ->assertDontSeeHtml('wire:poll.5s');
});

it('shows preparing while the run is staging, and the review once it is staged', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);
    $run->update(['status' => BatchRunStatus::Staging]);

    $page = rpPage($run)
        ->assertSeeHtml('data-state="preparing"')
        ->assertSeeHtml('wire:poll.5s')
        ->assertSee('Preparing the review…')
        ->assertDontSeeLivewire(ReviewStagedRun::class);

    $run->update(['status' => BatchRunStatus::Staged]);

    $page->call('$refresh')
        ->assertSeeHtml('data-state="review"')
        ->assertDontSeeHtml('wire:poll.5s')
        ->assertSeeLivewire(ReviewStagedRun::class);
});

it('shows a failed run read-only with its failure report', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);
    $run->update(['status' => BatchRunStatus::Failed, 'failed' => 1]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '1', 'reason' => 'job failed: boom', 'input' => ['name' => 'b']]);

    rpPage($run)
        ->assertSeeHtml('data-state="failed"')
        ->assertSee('This run failed')
        ->assertSee('job failed: boom')
        ->assertSeeHtml(e(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Csv)))
        ->assertSeeHtml(e(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Xlsx)))
        ->assertDontSeeLivewire(ReviewStagedRun::class)
        ->assertDontSeeHtml('wire:poll.5s')
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertNotified('This run is not awaiting review (status: failed).');

    expect(SeedCategory::query()->count())->toBe(0);
});

// ── Notification link ────────────────────────────────────────────

it('links the ready-for-review notification to the review page', function () {
    $me = rpUser(1);

    // As in a queue worker: no current panel — the first panel with the review pages is used.
    Filament::setCurrentPanel(null);

    $run = rpStageQueued($me);

    $urls = $me->fresh()->notifications()->get()
        ->flatMap(fn ($n) => collect($n->data['actions'] ?? [])->pluck('url')->filter())
        ->values()
        ->all();

    expect($urls)->toBe([url('/reviews/solaris-reviews/'.$run->id)])
        ->and(StagedRunReviewUrl::for($run))->toBe(url('/reviews/solaris-reviews/'.$run->id));

    // An app's own resolver wins.
    StagedRunReviewUrl::resolveUsing(fn (SolarisBatchRun $run): string => 'https://app.test/r/'.$run->id);
    expect(StagedRunReviewUrl::for($run))->toBe('https://app.test/r/'.$run->id);

    // A run the page cannot rebuild gets no link.
    StagedRunReviewUrl::resolveUsing(null);
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'blockers' => ['a closure completion message']]]]);
    expect(StagedRunReviewUrl::for($run->fresh()))->toBeNull();
});
