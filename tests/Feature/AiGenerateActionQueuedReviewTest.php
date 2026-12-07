<?php

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Jobs\CommitStagedChunkJob;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Concerns\WithReviewsPanel;
use Statikbe\FilamentSolaris\Tests\Fixtures\LookupTool;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\QueuedReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewRowGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 60: AiGenerateAction ->withPreview() + ->queued() stages the run on the
 * queue (sync here), tells the user the review is being prepared, and the
 * "ready" notification links to the review page, where it is approved.
 */

uses(WithReviewsPanel::class);

beforeEach(function () {
    Sleep::fake();
    AiGenerateActionFake::reset();
    RecordingStagedRunConfigurator::reset();
    StagedRunReviewUrl::resolveUsing(null);

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });

    $laravel = dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations';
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
    Filament::setTenant(null, isQuiet: true);
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingStagedRunConfigurator::reset();
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function qrSignIn(int $id = 1): NotifiableUser
{
    $user = NotifiableUser::query()->find($id)
        ?? NotifiableUser::create(['id' => $id, 'name' => "User {$id}", 'email' => "user{$id}@x.test", 'password' => 'x']);
    test()->actingAs($user);

    return $user;
}

function qrSeedResponse(): array
{
    return [
        'records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A'], ['_index' => 1, 'name' => 'Bolt', 'description' => 'B']],
        'failed' => [],
    ];
}

function qrReviewUrl(SolarisBatchRun $run): string
{
    return url('/reviews/solaris-reviews/'.$run->id);
}

/** @return array<int, string> the URLs of the user's database notifications' actions */
function qrNotificationUrls(NotifiableUser $user): array
{
    return $user->fresh()->notifications()->get()
        ->flatMap(fn ($n) => collect($n->data['actions'] ?? [])->pluck('url')->filter())
        ->values()
        ->all();
}

/** A run of `$action` on the fixture page, as an earlier request left it. */
function qrRun(string $action, BatchRunStatus $status, array $meta = []): SolarisBatchRun
{
    $run = SolarisBatchRun::query()->create([
        'action_name' => $action,
        'user_id' => '1',
        'page' => QueuedReviewGenerateComponent::class,
        'status' => $status,
        'total' => 1,
        'meta' => ['userInput' => [], 'staging' => ['columns' => ['name', 'description']], ...$meta],
    ]);

    $run->stagedRecords()->create(['position' => 0, 'source' => [], 'proposed' => ['name' => 'Row', 'description' => 'D'], 'status' => 'ready']);

    return $run;
}

// ── Queued staging from the action ───────────────────────────────

it('stages a queued preview (staged on return on sync: no preparing message), notifies with the page link, and approves on the page', function (string $action) {
    $me = qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->callAction($action)
        ->assertNotNotified((string) filament_solaris_trans('notifications.staging_queued'))
        // No overlay: the review happens on the review page.
        ->assertSet('mountedActions', []);

    $run = SolarisBatchRun::sole();

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['staging']['mode'])->toBe(AiGenerator::STAGING_MODE_QUEUED)
        ->and($run->action_name)->toBe($action)
        ->and($run->page)->toBe(QueuedReviewGenerateComponent::class)
        ->and($run->user_id)->toBe('1')
        ->and(SeedCategory::count())->toBe(0)
        ->and(qrNotificationUrls($me))->toBe([qrReviewUrl($run)]);

    Livewire::test(ReviewRun::class, ['run' => $run->id])
        ->assertSeeHtml('data-state="review"')
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);

    expect(SeedCategory::query()->orderBy('name')->pluck('description', 'name')->all())->toBe(['Acme' => 'A', 'Bolt' => 'B'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed);
})->with(['queued' => 'queuedSeed', 'closure-gated queued' => 'queuedSeedGated']);

it('keeps inline previews staged inline', function () {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('inlineSeed');

    $run = SolarisBatchRun::sole();
    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['staging']['mode'] ?? null)->toBeNull();
});

it('rejects a queued preview its run cannot be rebuilt from, before any run or AI call', function (string $action) {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    expect(fn () => Livewire::test(QueuedReviewGenerateComponent::class)->callAction($action))
        ->toThrow(InvalidArgumentException::class, '->reviewUsing(');

    expect(SolarisBatchRun::count())->toBe(0);
    AiGenerateAction::assertNotCalled();
})->with(['queued' => 'queuedImport', 'closure-gated queued' => 'queuedImportGated']);

it('forwards ->reviewUsing() to the queued staging: closures are accepted and the configurator\'s tools reach the worker', function () {
    qrSignIn();
    RecordingStagedRunConfigurator::$reviewers = ['1'];
    // The closure prompt over the rows is rendered at dispatch; the configurator restores it for refines.
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator
        ->prompt('Describe the categories.')
        ->tools([new LookupTool]);
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->callAction('configuredImport')
        ->assertHasNoErrors();

    $run = SolarisBatchRun::sole();

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['review']['configurator'])->toBe(RecordingStagedRunConfigurator::class)
        ->and(RecordingStagedRunConfigurator::$configuredRuns)->toContain($run->id)
        ->and(AiGenerator::stagedReviewConfigurator($run))->toBe(RecordingStagedRunConfigurator::class);

    AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Describe 2 categories.')
        && collect($prompt->tools ?? [...$prompt->agent->tools()])->contains(fn ($tool) => $tool instanceof LookupTool));

    // The review page rebuilds it through the configurator (prompt restored): a refine goes through, with the tools.
    $row = $run->stagedRecords()->where('position', 0)->firstOrFail();
    $row->addDraftComment('Longer');
    AiGenerateAction::fakeEach([['records' => [['_row' => $row->id, 'name' => 'Acme', 'description' => 'Longer']], 'failed' => []]]);

    Livewire::test(ReviewRun::class, ['run' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'refine', message: null)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'refine', ok: true);

    expect($row->fresh()->proposed)->toBe(['name' => 'Acme', 'description' => 'Longer']);
    AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '"_comment": "Longer"')
        && collect($prompt->tools ?? [...$prompt->agent->tools()])->contains(fn ($tool) => $tool instanceof LookupTool));
});

it('forwards ->reviewUsing() to an inline preview too', function () {
    qrSignIn();
    RecordingStagedRunConfigurator::$reviewers = ['1'];
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    $page = Livewire::test(QueuedReviewGenerateComponent::class)->callAction('configuredInlineImport');

    $run = SolarisBatchRun::sole();
    $page->assertRedirect(qrReviewUrl($run));

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['review']['configurator'])->toBe(RecordingStagedRunConfigurator::class)
        ->and(AiGenerator::stagedReviewConfigurator($run))->toBe(RecordingStagedRunConfigurator::class);
});

it('rejects an invalid ->reviewUsing() class on the action', function () {
    expect(fn () => AiGenerateAction::make('x')->reviewUsing(SeedCategory::class))
        ->toThrow(InvalidArgumentException::class, '->reviewUsing() expects a class implementing');
});

it('binds a queued review staged on a row to that row\'s record', function () {
    qrSignIn();
    $alpha = SeedCategory::query()->create(['name' => 'Alpha']);
    $beta = SeedCategory::query()->create(['name' => 'Beta']);
    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'Alpha child', 'description' => 'C']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'Beta child', 'description' => 'C']], 'failed' => []],
    ]);

    Livewire::test(ReviewRowGenerateComponent::class)
        ->callAction(TestAction::make('queuedRow')->table($alpha))
        ->assertHasNoErrors();

    $run = SolarisBatchRun::sole();

    expect($run->meta['review_record'])->toBe('record:'.$alpha->getMorphClass().'|'.$alpha->id)
        ->and($run->meta['staging']['mode'])->toBe(AiGenerator::STAGING_MODE_QUEUED)
        ->and($run->meta['review'])->toBeArray()
        ->and($run->status)->toBe(BatchRunStatus::Staged);

    Livewire::test(ReviewRowGenerateComponent::class)
        ->mountAction(TestAction::make('queuedRow')->table($alpha))
        ->assertActionMounted([TestAction::make('queuedRow')->table($alpha), TestAction::make(AiGenerateAction::RESUME_ACTION)]);

    // Beta has no unfinished review: the action (no form) stages a new run right away.
    Livewire::test(ReviewRowGenerateComponent::class)
        ->mountAction(TestAction::make('queuedRow')->table($beta))
        ->assertActionNotMounted([TestAction::make('queuedRow')->table($beta), TestAction::make(AiGenerateAction::RESUME_ACTION)]);

    expect(SolarisBatchRun::query()->whereKeyNot($run->id)->sole()->meta['review_record'])->toBe('record:'.$beta->getMorphClass().'|'.$beta->id);
});

// ── The unfinished reviews step ──────────────────────────────────

it('lists preparing and writing runs without Resume or Discard', function () {
    qrSignIn();
    $preparing = qrRun('queuedSeed', BatchRunStatus::Staging);
    $writing = qrRun('queuedSeed', BatchRunStatus::Processing, ['staging' => ['columns' => ['name'], 'mode' => 'queued', 'committing' => true]]);
    qrRun('queuedSeed', BatchRunStatus::Processing); // a plain run: not a review

    $page = Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('queuedSeed')
        ->assertActionMounted([TestAction::make('queuedSeed'), TestAction::make(AiGenerateAction::RESUME_ACTION)])
        ->assertMountedActionModalSee([
            (string) filament_solaris_trans('reviews.state.preparing'),
            (string) filament_solaris_trans('reviews.state.writing'),
        ])
        ->assertMountedActionModalSeeHtml([$preparing->id, $writing->id])
        ->assertMountedActionModalDontSeeHtml("mountAction('".AiGenerateAction::RESUME_RUN_ACTION."'")
        ->assertMountedActionModalDontSeeHtml("mountAction('".AiGenerateAction::DISCARD_RUN_ACTION."'");

    // Neither can be resumed or discarded by a crafted call.
    $page->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $preparing->id])
        ->assertNotified((string) filament_solaris_trans('review.notifications.not_found'));
    $page->call('mountAction', AiGenerateAction::DISCARD_RUN_ACTION, ['runId' => $writing->id]);

    expect($preparing->fresh()->status)->toBe(BatchRunStatus::Staging)
        ->and($writing->fresh()->status)->toBe(BatchRunStatus::Processing);
});

it('resumes a queued-staged run on the review page', function () {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('queuedSeed');
    $run = SolarisBatchRun::sole();

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('queuedSeed')
        ->assertActionMounted([TestAction::make('queuedSeed'), TestAction::make(AiGenerateAction::RESUME_ACTION)])
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertRedirect(qrReviewUrl($run));

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged);
});

it('resumes an inline-staged run on the review page when a panel has the review pages', function () {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('inlineSeed');
    $run = SolarisBatchRun::sole();

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('inlineSeed')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertRedirect(qrReviewUrl($run));
});

it('opens a fresh inline-staged run on the review page when a panel has the review pages', function () {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    $page = Livewire::test(QueuedReviewGenerateComponent::class)->callAction('inlineSeed');
    $run = SolarisBatchRun::sole();

    $page->assertRedirect(qrReviewUrl($run));

    expect($run->status)->toBe(BatchRunStatus::Staged);
});

it('opens a fresh inline-staged run in the overlay when the review page cannot host it', function () {
    qrSignIn();
    StagedRunReviewUrl::resolveUsing(fn (): ?string => null);
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    $page = Livewire::test(QueuedReviewGenerateComponent::class)->callAction('inlineSeed');
    $run = SolarisBatchRun::sole();

    $page->assertNoRedirect()
        ->assertActionMounted([TestAction::make('inlineSeed'), TestAction::make(AiGenerateAction::REVIEW_ACTION)])
        ->assertSet('mountedActions.1.arguments.runId', $run->id);
});

it('resumes in the overlay when the review page cannot host the run', function () {
    qrSignIn();
    // Without a link (an app resolver that gives none) the action hosts the review itself.
    StagedRunReviewUrl::resolveUsing(fn (): ?string => null);
    AiGenerateAction::fakeEach([qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('queuedSeed');
    $run = SolarisBatchRun::sole();

    $page = Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('queuedSeed')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertNoRedirect()
        ->assertActionMounted([TestAction::make('queuedSeed'), TestAction::make(AiGenerateAction::REVIEW_ACTION)])
        ->assertSet('mountedActions.1.arguments.runId', $run->id);

    // Approving a queued-staged run from the overlay writes on the (sync) queue.
    $page->callMountedAction(['reviewRunId' => $run->id, 'reviewOperation' => 'commit', 'reviewMessage' => null])
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);

    expect(SeedCategory::count())->toBe(2)
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed);
});

it('leaves out and reports an unfinished review whose configurator throws, listing the others', function () {
    qrSignIn();
    RecordingStagedRunConfigurator::$reviewers = ['1'];
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->prompt('Describe the categories.');
    AiGenerateAction::fakeEach([qrSeedResponse(), qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('configuredImport');
    $faulty = SolarisBatchRun::sole();
    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('configuredImport')
        ->callMountedAction();
    $fine = SolarisBatchRun::query()->whereKeyNot($faulty->id)->sole();

    RecordingStagedRunConfigurator::$canReviewUsing = fn ($user, SolarisBatchRun $run): bool => $run->id === $faulty->id
        ? throw new RuntimeException('configurator exploded')
        : true;
    Exceptions::fake();

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('configuredImport')
        ->assertActionMounted([TestAction::make('configuredImport'), TestAction::make(AiGenerateAction::RESUME_ACTION)])
        ->assertMountedActionModalSeeHtml($fine->id)
        ->assertMountedActionModalDontSeeHtml($faulty->id)
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $faulty->id])
        ->assertNotified((string) filament_solaris_trans('review.notifications.not_found'));

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'configurator exploded');
});

it('resumes in the overlay when the panel visibility gate shuts the user out of the review page', function () {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('queuedSeed');
    $run = SolarisBatchRun::sole();

    // The review pages' panels hide Solaris from this user; the action runs on a panel without the plugin.
    foreach (['reviews', 'reviews-b'] as $id) {
        Filament::getPanel($id)->getPlugin('filament-solaris')->visible(false);
    }
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('queuedSeed')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertNoRedirect()
        ->assertActionMounted([TestAction::make('queuedSeed'), TestAction::make(AiGenerateAction::REVIEW_ACTION)])
        ->assertSet('mountedActions.1.arguments.runId', $run->id);

    // A notification built without a viewer (a queue worker) still links to the page.
    expect(StagedRunReviewUrl::for($run))->toBe(qrReviewUrl($run));
});

it('tells the user the rows are being written when the overlay approves a queued-staged run on the queue', function () {
    qrSignIn();
    StagedRunReviewUrl::resolveUsing(fn (): ?string => null);
    AiGenerateAction::fakeEach([qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('queuedSeed');
    $run = SolarisBatchRun::sole();

    Bus::fake();

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('queuedSeed')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->callMountedAction(['reviewRunId' => $run->id, 'reviewOperation' => 'commit', 'reviewMessage' => null])
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true)
        ->assertNotified((string) filament_solaris_trans('reviews.page.writing_started'))
        ->assertSet('mountedActions', []);

    Bus::assertBatched(fn ($batch) => $batch->jobs->first() instanceof CommitStagedChunkJob);
    expect($run->fresh()->status)->toBe(BatchRunStatus::Processing)
        ->and(SeedCategory::count())->toBe(0);
});

it('resumes in the overlay a run the review page cannot rebuild, even when a URL resolves', function (bool $appResolver) {
    qrSignIn();
    if ($appResolver) {
        // An app resolver returns a URL for every run, rebuildable or not.
        StagedRunReviewUrl::resolveUsing(fn (SolarisBatchRun $run): string => 'https://app.test/reviews/'.$run->id);
    }
    AiGenerateAction::fakeEach([qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('inlineImport');
    $run = SolarisBatchRun::sole();

    expect(ReviewRun::canBeReviewedHere($run))->toBeFalse();

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('inlineImport')
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])
        ->assertNoRedirect()
        ->assertActionMounted([TestAction::make('inlineImport'), TestAction::make(AiGenerateAction::REVIEW_ACTION)])
        ->assertSet('mountedActions.1.arguments.runId', $run->id);
})->with(['app resolver' => true, 'plugin page' => false]);

it('sends no preparing message when the run is already staged on return (sync queue)', function () {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->callAction('queuedSeed')
        ->assertNotNotified((string) filament_solaris_trans('notifications.staging_queued'));

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Staged);
});

it('says the review is being prepared while the run is still staging', function () {
    qrSignIn();
    Bus::fake();

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->callAction('queuedSeed')
        ->assertNotified((string) filament_solaris_trans('notifications.staging_queued'))
        ->assertSet('mountedActions', []);

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Staging);
});

it('fails a queued run whose every row failed with an error: nothing thrown, no stray state', function () {
    $me = qrSignIn();
    AiGenerateAction::fakeError('provider down');

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->callAction('queuedSeed')
        ->assertHasNoErrors()
        ->assertSet('mountedActions', [])
        ->assertNotNotified((string) filament_solaris_trans('notifications.staging_queued'));

    $run = SolarisBatchRun::sole();

    // Nothing to review: the run fails and its user gets the failure notification instead.
    expect($run->status)->toBe(BatchRunStatus::Failed)
        ->and($run->failed)->toBeGreaterThan(0)
        ->and(SeedCategory::count())->toBe(0)
        ->and($me->fresh()->notifications()->sole()->data['title'])->toStartWith('Preparing the review failed');
});

it('discards a queued-staged run from the step as before', function () {
    qrSignIn();
    AiGenerateAction::fakeEach([qrSeedResponse()]);
    Livewire::test(QueuedReviewGenerateComponent::class)->callAction('queuedSeed');
    $run = SolarisBatchRun::sole();

    Livewire::test(QueuedReviewGenerateComponent::class)
        ->mountAction('queuedSeed')
        ->call('mountAction', AiGenerateAction::DISCARD_RUN_ACTION, ['runId' => $run->id])
        ->callMountedAction();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Discarded);
});
