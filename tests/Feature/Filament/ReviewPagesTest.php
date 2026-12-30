<?php

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
use Statikbe\FilamentSolaris\Filament\Pages\Reviews;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\CommitStagedChunkJob;
use Statikbe\FilamentSolaris\Livewire\ReviewRunProblems;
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
use Statikbe\FilamentSolaris\Tests\Fixtures\PanelUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewTeam;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingStagedRunConfigurator;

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

    Schema::dropIfExists('review_teams');
    Schema::create('review_teams', function ($table) {
        $table->id();
        $table->string('name');
    });

    PanelUser::$panels = [];
    Reviews::$candidateLimit = 500;

    Filament::setCurrentPanel(Filament::getPanel('reviews'));
    Filament::setTenant(null, isQuiet: true);
});

afterEach(function () {
    AiGeneratorFake::reset();
    AllowListStagedRunConfigurator::reset();
    RecordingStagedRunConfigurator::reset();
    Filament::setTenant(null, isQuiet: true);
    Reviews::$candidateLimit = 500;
    Schema::dropIfExists('review_teams');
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

function rpProblems(SolarisBatchRun $run): Testable
{
    return Livewire::test(ReviewRunProblems::class, ['runId' => $run->id]);
}

/** A closed run of `$me` with the given problems: [identifier, type, reason, input, is_error]. */
function rpClosedRunWithProblems(NotifiableUser $me, array $problems, ?string $configurator = null): SolarisBatchRun
{
    $run = rpStage($me, $configurator);
    $run->update(['status' => BatchRunStatus::Completed, 'failed' => count($problems)]);

    foreach ($problems as [$identifier, $type, $reason, $input, $isError]) {
        SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => $type, 'identifier' => $identifier, 'reason' => $reason, 'input' => $input, 'is_error' => $isError]);
    }

    return $run;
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
        ->and(Reviews::getNavigationIcon())->toBe(Heroicon::OutlinedClipboardDocumentCheck)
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

it('leaves out and reports a run whose configurator throws, listing the others', function () {
    $me = rpUser(1);
    $own = rpStage($me);
    $faulty = rpStage($me, ThrowingStagedRunConfigurator::class);

    rpSignIn(1);
    Exceptions::fake();

    Livewire::test(Reviews::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$faulty]);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'configurator exploded');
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

it('applies the message to all rows from the page, rebuilding the generator from the run', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);
    [$a, $b] = [rpRow($run, 0), rpRow($run, 1)];
    $b->exclude();

    AiGenerator::fake(['records' => [['_row' => $a->id, 'name' => 'Alpha']], 'failed' => []]);

    rpPage($run)
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine_all', message: 'Write names in full.', rows: [(string) $a->id, (string) $b->id])
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine_all', ok: true)
        ->assertNotified('The AI revised the rows.')
        ->assertSeeHtml('data-state="review"');

    AiGenerator::assertCalledWithRows(fn (array $rows): bool => array_column($rows, '_row') === [$a->id]
        && $rows[0]['_comment'] === 'Write names in full.');

    expect($a->fresh()->proposed)->toBe(['name' => 'Alpha'])
        ->and($a->fresh()->comments[0])->toMatchArray(['scope' => 'all'])
        ->and($b->fresh()->comments)->toBe([])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged);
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
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '1', 'reason' => 'job failed: boom', 'is_error' => true, 'input' => ['name' => 'b']]);

    config()->set('app.debug', false);

    rpProblems($run)
        ->assertSee((string) filament_solaris_trans('reviews.page.problem_error'))
        ->assertDontSee('boom')
        ->assertSeeHtml(e(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Csv)))
        ->assertSeeHtml(e(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Xlsx)));

    rpPage($run)
        ->assertSeeHtml('data-state="failed"')
        ->assertSee('This run failed')
        ->assertSeeLivewire(ReviewRunProblems::class)
        ->assertDontSeeLivewire(ReviewStagedRun::class)
        ->assertDontSeeHtml('wire:poll.5s')
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertNotified('This run is not awaiting review (status: failed).');

    expect(SeedCategory::query()->count())->toBe(0);
});

it('shows a colleague exception reasons as a generic text and no failure report; the stager gets the report; debug shows them raw', function () {
    $me = rpUser(1);
    rpUser(2);
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = rpStage($me, AllowListStagedRunConfigurator::class);
    $run->update(['status' => BatchRunStatus::Failed, 'failed' => 3]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '0', 'reason' => 'not a category', 'input' => ['name' => 'a']]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '1', 'reason' => 'write error: SQLSTATE[23000] secret_table', 'is_error' => true, 'input' => ['name' => 'b']]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'hook_error', 'identifier' => '2', 'reason' => 'row hook error: /var/www/secret.php', 'is_error' => true, 'input' => ['name' => 'c']]);
    // A bare exception message without any prefix (ProcessChunkJob's from-scratch failure) is hidden by its flag alone.
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => null, 'reason' => 'cURL error 7: db.internal:5432', 'is_error' => true, 'input' => null]);
    $csv = e(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Csv));
    $xlsx = e(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Xlsx));

    config()->set('app.debug', false);
    rpSignIn(2);

    rpProblems($run)
        ->assertSee('not a category')
        ->assertSee((string) filament_solaris_trans('reviews.page.problem_error'))
        ->assertDontSee('secret_table')
        ->assertDontSee('secret.php')
        ->assertDontSee('db.internal')
        ->assertDontSeeHtml($csv)
        ->assertDontSeeHtml($xlsx);

    rpSignIn(1);

    rpProblems($run)
        ->assertDontSee('secret_table')
        ->assertSeeHtml($csv)
        ->assertSeeHtml($xlsx);

    config()->set('app.debug', true);
    rpSignIn(2);

    rpProblems($run)
        ->assertSee('not a category')
        ->assertSee('write error: SQLSTATE[23000] secret_table')
        ->assertSee('row hook error: /var/www/secret.php')
        ->assertSee('cURL error 7: db.internal:5432')
        ->assertDontSeeHtml($csv);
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

// ── Fix round 1: tenancy ─────────────────────────────────────────

/** Switch to the tenant panel `teams`, in `$team`. */
function rpInTeam(?ReviewTeam $team): void
{
    Filament::setCurrentPanel(Filament::getPanel('teams'));
    Filament::setTenant($team, isQuiet: true);
}

function rpTenantHint(ReviewTeam $team): array
{
    return ['type' => $team->getMorphClass(), 'key' => (string) $team->getKey()];
}

it('records the tenant a run was staged in, inline and on the queue', function () {
    $team = ReviewTeam::create(['name' => 'A']);
    $me = rpSignIn(1);

    rpInTeam($team);
    $inline = rpStage($me);
    $queued = rpStageQueued($me);

    expect($inline->meta['review']['tenant'])->toBe(rpTenantHint($team))
        ->and($queued->meta['review']['tenant'])->toBe(rpTenantHint($team))
        ->and(AiGenerator::stagedReviewTenant($inline))->toBe(rpTenantHint($team))
        ->and(AiGenerator::stagedReviewTenant($queued))->toBe(rpTenantHint($team));

    // Outside a tenant panel there is none.
    Filament::setCurrentPanel(Filament::getPanel('reviews'));
    $plain = rpStage($me);

    expect($plain->meta['review']['tenant'])->toBeNull()
        ->and(AiGenerator::stagedReviewTenant($plain))->toBeNull();
});

it('keeps a run staged in one tenant out of another tenant: not listed, not openable, not approvable', function () {
    $a = ReviewTeam::create(['name' => 'A']);
    $b = ReviewTeam::create(['name' => 'B']);
    $me = rpSignIn(1);

    rpInTeam($a);
    $inA = rpStage($me);
    rpInTeam($b);
    $inB = rpStage($me);

    Livewire::test(Reviews::class)
        ->assertCanSeeTableRecords([$inB])
        ->assertCanNotSeeTableRecords([$inA]);

    rpPage($inA)->assertNotFound();
    Livewire::test(ReviewStagedRun::class, ['runId' => $inA->id])->assertForbidden();

    $ok = ReviewOperation::Commit->handle($inA->id, fn (SolarisBatchRun $run): AiGenerator => AiGenerator::fromStagedRun($run));

    expect($ok)->toBeFalse()
        ->and($inA->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::query()->count())->toBe(0);

    // In its own tenant it is listed and opens; the URL carries the tenant.
    rpInTeam($a);

    Livewire::test(Reviews::class)->assertCanSeeTableRecords([$inA])->assertCanNotSeeTableRecords([$inB]);
    rpPage($inA)->assertOk()->assertSeeHtml('data-state="review"');
});

it('does not widen a run to another tenant through a tampered tenant hint', function () {
    $a = ReviewTeam::create(['name' => 'A']);
    $b = ReviewTeam::create(['name' => 'B']);
    $me = rpSignIn(1);

    rpInTeam($a);
    $run = rpStage($me);
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'tenant' => rpTenantHint($b)]]]);

    rpInTeam($b);
    Livewire::test(Reviews::class)->assertCanNotSeeTableRecords([$run]);
    rpPage($run)->assertNotFound();

    // The hint no longer matches the trusted copy: refused in its own tenant too.
    rpInTeam($a);
    Livewire::test(Reviews::class)->assertCanNotSeeTableRecords([$run]);
    rpPage($run)->assertNotFound();
});

it('keeps tenant runs off a panel without tenancy', function () {
    $a = ReviewTeam::create(['name' => 'A']);
    $me = rpSignIn(1);

    rpInTeam($a);
    $inA = rpStage($me);

    Filament::setCurrentPanel(Filament::getPanel('reviews'));
    $plain = rpStage($me);

    // A tenant still set from elsewhere does not count on a panel without tenancy.
    Filament::setTenant($a, isQuiet: true);

    Livewire::test(Reviews::class)
        ->assertCanSeeTableRecords([$plain])
        ->assertCanNotSeeTableRecords([$inA]);

    rpPage($inA)->assertNotFound();
    rpPage($plain)->assertOk();

    // And a run without a tenant is not listed in a tenant panel.
    rpInTeam($a);
    Livewire::test(Reviews::class)->assertCanNotSeeTableRecords([$plain]);
    rpPage($plain)->assertNotFound();
});

it('tells whether a run belongs to the current tenant', function () {
    $a = ReviewTeam::create(['name' => 'A']);
    $b = ReviewTeam::create(['name' => 'B']);
    $me = rpSignIn(1);

    rpInTeam($a);
    $inA = rpStage($me);

    rpInTeam($b);
    expect($inA->fresh()->belongsToCurrentTenant())->toBeFalse();

    rpInTeam($a);
    expect($inA->fresh()->belongsToCurrentTenant())->toBeTrue();
});

it('links the notification of a tenant run to the review page in its tenant', function () {
    $a = ReviewTeam::create(['name' => 'A']);
    $me = rpUser(1);

    rpInTeam($a);
    $run = rpStage($me);

    // As in a queue worker: no current panel nor tenant.
    Filament::setCurrentPanel(null);
    Filament::setTenant(null, isQuiet: true);

    expect(StagedRunReviewUrl::for($run))->toBe(url('/teams/'.$a->getKey().'/solaris-reviews/'.$run->id));
});

// ── Fix round 1: candidates, polling, users ──────────────────────

it('lists the user\'s own runs even when many configurator runs are newer, and says when a cap is hit', function () {
    AllowListStagedRunConfigurator::$allowed = ['1'];
    $me = rpUser(1);
    $colleague = rpUser(2);

    $own = rpStage($me);
    $this->travel(1)->minutes();
    $hinted = collect(range(1, 3))->map(function () use ($colleague) {
        $this->travel(1)->minutes();

        return rpStage($colleague, AllowListStagedRunConfigurator::class);
    });

    Reviews::$candidateLimit = 2;
    rpSignIn(1);

    Livewire::test(Reviews::class)
        ->assertCanSeeTableRecords([$own, $hinted[2], $hinted[1]])
        ->assertCanNotSeeTableRecords([$hinted[0]])
        ->assertSee('Only the most recent reviews are listed');

    Reviews::$candidateLimit = 500;

    Livewire::test(Reviews::class)
        ->assertCanSeeTableRecords([$own, ...$hinted])
        ->assertDontSee('Only the most recent reviews are listed');
});

it('polls only while a listed run is preparing or being written', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);

    expect(Livewire::test(Reviews::class)->instance()->getTable()->getPollingInterval())->toBeNull();

    $run->update(['status' => BatchRunStatus::Staging]);

    expect(Livewire::test(Reviews::class)->instance()->getTable()->getPollingInterval())->toBe('10s');
});

it('loads the users who started the listed runs in one query', function () {
    AllowListStagedRunConfigurator::$allowed = ['1'];
    foreach ([1, 2, 3] as $id) {
        rpStage(rpUser($id), AllowListStagedRunConfigurator::class);
    }

    rpSignIn(1);

    DB::enableQueryLog();
    Livewire::test(Reviews::class)
        ->assertSee('User 2')
        ->assertSee('User 3');

    $userQueries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'from "users"'));
    DB::disableQueryLog();

    expect($userQueries)->toHaveCount(1);
});

it('returns 404 for a run that was never staged', function () {
    $me = rpSignIn(1);
    $run = SolarisBatchRun::create(['action_name' => 'import', 'user_id' => (string) $me->getKey(), 'status' => BatchRunStatus::Staged, 'meta' => []]);

    rpPage($run)->assertNotFound();
});

it('names the action in the not-here text', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);
    $run->update(['action_name' => 'importCategories', 'meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'restore' => ['a closure sanitizer']]]]);

    rpPage($run)->assertSee('Continue it from the action that started it (Import Categories).');
});

it('links the notification to a review panel the run\'s user can access', function () {
    config()->set('auth.providers.users.model', PanelUser::class);
    PanelUser::$panels = ['reviews-b'];
    $me = PanelUser::create(['id' => 1, 'name' => 'User 1', 'email' => 'u1@x.test', 'password' => 'x']);

    Filament::setCurrentPanel(null);
    $run = rpStage($me);

    expect(StagedRunReviewUrl::for($run))->toBe(url('/reviews-b/solaris-reviews/'.$run->id));

    // None accessible: the first panel with the pages.
    PanelUser::$panels = [];
    expect(StagedRunReviewUrl::for($run))->toBe(url('/reviews/solaris-reviews/'.$run->id));
});

// ── Problems table ───────────────────────────────────────────────

it('lists no problems table on a run without problems', function () {
    $me = rpSignIn(1);
    $run = rpStage($me);
    $run->update(['status' => BatchRunStatus::Completed]);

    rpPage($run)->assertDontSeeLivewire(ReviewRunProblems::class);
});

it('numbers each problem as the review table numbered its row, in row order', function () {
    $me = rpSignIn(1);
    $run = rpClosedRunWithProblems($me, [
        ['9', 'failure', 'duplicate email', ['name' => 'The Admin'], false],
        ['10', 'discard', 'duplicate of line 1', ['name' => 'Jan'], false],
        ['6', 'failure', 'duplicate email', ['name' => 'Pieter'], false],
        [null, 'failure', 'no input row', null, false],
    ]);
    $problems = $run->problems()->get()->keyBy('identifier');

    expect($run->meta['staging']['identified_by'])->toBe('position');

    rpProblems($run)
        ->assertCanSeeTableRecords([$problems['6'], $problems['9'], $problems['10']], inOrder: true)
        ->assertTableColumnFormattedStateSet('identifier', '7', $problems['6'])
        ->assertTableColumnFormattedStateSet('identifier', '11', $problems['10'])
        ->assertTableColumnFormattedStateSet('identifier', '—', $run->problems()->whereNull('identifier')->sole());
});

it('shows a record key as is for a run identified by keys', function () {
    $me = rpSignIn(1);
    $run = rpClosedRunWithProblems($me, [['42', 'failure', 'write error', ['name' => 'x'], false]]);
    $run->update(['meta' => [...$run->meta, 'staging' => [...$run->meta['staging'], 'identified_by' => 'key']]]);

    rpProblems($run)
        ->assertTableColumnFormattedStateSet('identifier', '42', $run->problems()->sole())
        ->assertSee((string) filament_solaris_trans('reviews.problems.columns.record'));
});

it('shows the raw identifier for a run staged before rows were numbered', function () {
    $me = rpSignIn(1);
    $run = rpClosedRunWithProblems($me, [['6', 'failure', 'boom', ['name' => 'x'], false]]);
    $run->update(['meta' => [...$run->meta, 'staging' => array_diff_key($run->meta['staging'], ['identified_by' => true])]]);

    rpProblems($run)->assertTableColumnFormattedStateSet('identifier', '6', $run->problems()->sole());
});

it('shows each problem\'s kind, input and reason', function () {
    $me = rpSignIn(1);
    $run = rpClosedRunWithProblems($me, [
        ['0', 'failure', 'not a category', ['name' => 'Acme', 'email' => 'a@acme.test'], false],
        ['1', 'discard', 'skipped', ['name' => 'Bolt'], false],
        ['2', 'hook_error', 'row hook error: x', ['name' => 'Crane'], true],
    ]);
    $problems = $run->problems()->orderBy('identifier')->get();

    rpProblems($run)
        ->assertTableColumnFormattedStateSet('type', 'Failed', $problems[0])
        ->assertTableColumnFormattedStateSet('type', 'Discarded', $problems[1])
        ->assertTableColumnFormattedStateSet('type', 'Hook error', $problems[2])
        ->assertTableColumnFormattedStateSet('input', 'Acme · a@acme.test', $problems[0])
        ->assertSee('not a category');
});

it('opens a problem with its full reason and input', function () {
    $me = rpSignIn(1);
    config()->set('app.debug', true);
    $reason = 'handler error: '.str_repeat('SQLSTATE duplicate entry ', 20);
    $run = rpClosedRunWithProblems($me, [['6', 'failure', $reason, ['name' => 'Pieter Claes', 'email' => 'pieter@acme.test'], true]]);

    rpProblems($run)
        ->mountTableAction('view', $run->problems()->sole())
        ->assertMountedActionModalSee(['Row 7', 'Pieter Claes', 'pieter@acme.test', trim($reason)]);
});

it('searches the input and the reasons the viewer may see, not hidden exception messages', function () {
    $me = rpSignIn(1);
    config()->set('app.debug', false);
    $run = rpClosedRunWithProblems($me, [
        ['0', 'failure', 'not a category', ['name' => 'Acme'], false],
        ['1', 'failure', 'write error: secret_table', ['name' => 'Bolt'], true],
    ]);
    [$a, $b] = $run->problems()->orderBy('identifier')->get()->all();

    rpProblems($run)
        ->searchTable('category')->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b])
        ->searchTable('Bolt')->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a])
        ->searchTable('secret_table')->assertCanNotSeeTableRecords([$a, $b]);
});

it('takes the Reviews navigation icon from SolarisIcon, with no plugin setter for it', function () {
    rpSignIn(1);
    FilamentIcon::register(['solaris::navigation.reviews' => Heroicon::OutlinedBeaker]);

    expect(Reviews::getNavigationIcon())->toBe(Heroicon::OutlinedBeaker)
        ->and(method_exists(FilamentSolarisPlugin::class, 'reviewsNavigationIcon'))->toBeFalse()
        ->and(method_exists(FilamentSolarisPlugin::class, 'getReviewsNavigationIcon'))->toBeFalse();
});

it('renders the overridden icons of the problem kinds and the error marker', function () {
    $me = rpSignIn(1);
    FilamentIcon::register([
        'solaris::problems.tab.all' => 'heroicon-o-list-bullet',
        'solaris::problems.kind.discard' => 'heroicon-o-trash',
        'solaris::problems.error' => new HtmlString('<svg data-test="problem-error"></svg>'),
        'solaris::review.row.open' => new HtmlString('<svg data-test="problem-open"></svg>'),
    ]);
    $run = rpClosedRunWithProblems($me, [['0', 'failure', 'a', null, true], ['1', 'discard', 'b', null, false]]);

    $component = rpProblems($run);

    expect($component->instance()->tabs())->toBe([
        'all' => ['icon' => 'heroicon-o-list-bullet', 'color' => 'gray', 'count' => 2],
        'failure' => ['icon' => 'heroicon-o-x-circle', 'color' => 'danger', 'count' => 1],
        'discard' => ['icon' => 'heroicon-o-trash', 'color' => 'gray', 'count' => 1],
    ]);

    $component->assertSeeHtml('data-test="problem-error"')->assertSeeHtml('data-test="problem-open"');
});

it('shows kind tabs only when the run has more than one kind of problem', function () {
    $me = rpSignIn(1);
    $single = rpClosedRunWithProblems($me, [['0', 'failure', 'a', null, false], ['1', 'failure', 'b', null, false]]);

    expect(rpProblems($single)->instance()->tabs())->toBe([]);

    $mixed = rpClosedRunWithProblems($me, [['0', 'failure', 'a', null, false], ['1', 'discard', 'b', null, false]]);
    [$failure, $discard] = $mixed->problems()->orderBy('identifier')->get()->all();

    $component = rpProblems($mixed);

    expect(array_map(fn (array $tab): int => $tab['count'], $component->instance()->tabs()))
        ->toBe(['all' => 2, 'failure' => 1, 'discard' => 1]);

    $component->set('activeTab', 'discard')
        ->assertCanSeeTableRecords([$discard])->assertCanNotSeeTableRecords([$failure]);
});

it('refuses the problems of a run the user may not review', function () {
    $me = rpUser(1);
    $run = rpClosedRunWithProblems($me, [['0', 'failure', 'a', null, false]]);
    rpSignIn(2);

    rpProblems($run)->assertForbidden();
});

it('records how a run identifies its rows when it is staged', function () {
    $me = rpUser(1);

    expect(rpStage($me)->meta['staging']['identified_by'])->toBe('position');

    AiGenerator::fake(['records' => [], 'failed' => []]);
    $category = SeedCategory::query()->create(['name' => 'a']);
    $run = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from(SeedCategory::query()->whereKey($category->id)))
        ->resultsTo(Update::records())
        ->stageInline();
    AiGeneratorFake::reset();

    expect($run->meta['staging']['identified_by'])->toBe('key');
});

it('has a general title when no run is loaded', function () {
    // Filament Shield resolves every page without mounting it and reads its title.
    expect(resolve(ReviewRun::class)->getTitle())
        ->toBe(filament_solaris_trans('reviews.page.breadcrumb'));
});
