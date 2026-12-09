<?php

use Illuminate\Database\QueryException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\CommitStagedChunkJob;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\ClosureTestRecord;
use Statikbe\FilamentSolaris\Tests\Fixtures\LookupTool;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\ResultCountCompletionMessage;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
    RecordingHandler::$received = [];
    RecordingChunkHandler::reset();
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
    if (! Schema::hasTable('users')) {
        foreach (glob($laravel.'/*_create_users_table.php') as $file) {
            (include $file)->up();
        }
    }
    if (! Schema::hasTable('notifications')) {
        foreach (glob($laravel.'/notifications/*_create_notifications_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);
});

afterEach(function () {
    AiGeneratorFake::reset();
    SeedCategory::flushEventListeners();
    RecordingStagedRunConfigurator::reset();
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function qcStager(): NotifiableUser
{
    $user = NotifiableUser::create(['name' => 'Stager', 'email' => 'qc-stager@x.test', 'password' => 'x']);
    // A run staged with the configurator: its canReview() decides, and lets the stager in.
    RecordingStagedRunConfigurator::$reviewers = [(string) $user->getKey()];

    return $user;
}

function qcRowAt(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

/** The review page's generator: rebuilt from the run, acting as `$user`. */
function qcReviewer(SolarisBatchRun $run, NotifiableUser $user): AiGenerator
{
    return AiGenerator::fromStagedRun($run->fresh())->forUser($user);
}

/** Comment on the row at `$position` and refine it to `$fields` on the rebuilt generator. */
function qcRefine(SolarisBatchRun $run, NotifiableUser $user, int $position, array $fields): void
{
    $row = qcRowAt($run, $position);
    $row->addDraftComment('Change it');

    AiGenerator::fake(['records' => [['_row' => $row->id, ...$fields]], 'failed' => []]);

    qcReviewer($run, $user)->refine($run->fresh(), null, AiGenerator::stagedRunOptions($run->fresh()));
}

/** Approve the way the review page does: rebuilt generator + the run's stored options. */
function qcApprove(SolarisBatchRun $run, NotifiableUser $user): BatchSummary|SolarisBatchRun
{
    $run = $run->fresh();

    return qcReviewer($run, $user)->commit($run, AiGenerator::stagedRunOptions($run));
}

function qcVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

/** Stage `$rows` as a create run on the (sync) queue. */
function qcStageCreate(NotifiableUser $user, array $rows, int $perCall = 10, ?Queued $options = null): SolarisBatchRun
{
    return AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from($rows)->perCall($perCall))
        ->resultsTo(Create::records())
        ->stageQueued($options);
}

// ── Queued approve end to end (sync queue) ───────────────────────

it('approves a queued create review on the queue: refined values written, excluded skipped, failures reported, staged rows deleted', function () {
    $user = qcStager();

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => [['identifier' => '1', 'reason' => 'not a category']]],
    ]);

    $run = qcStageCreate($user, [['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd']], 2, Queued::make()->onCompletion([RecordingHandler::class]));

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->fresh()->meta['staging']['mode'])->toBe('queued');

    qcRefine($run, $user, 0, ['name' => 'A refined']);
    qcRowAt($run, 1)->exclude();

    $result = qcApprove($run, $user);
    $fresh = $run->fresh();

    expect($result)->toBeInstanceOf(SolarisBatchRun::class)
        ->and(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A refined', 'C'])
        ->and($fresh->status)->toBe(BatchRunStatus::Completed)
        ->and($fresh->finished_at)->not->toBeNull()
        ->and($fresh->succeeded)->toBe(2)
        ->and($fresh->failed)->toBe(1)
        ->and($fresh->total)->toBe(3)
        ->and($fresh->meta['staged_total'])->toBe(4)
        ->and($fresh->stagedRecords()->count())->toBe(0)
        ->and(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->queued)->toBeTrue()
        ->and(RecordingHandler::$received[0]->status)->toBe(BatchRunStatus::Completed)
        ->and(RecordingHandler::$received[0]->succeeded)->toBe(2)
        ->and(RecordingHandler::$received[0]->failed)->toBe(1);

    $problem = SolarisBatchProblem::query()->sole();
    expect($problem->type)->toBe('failure')
        ->and($problem->identifier)->toBe('3')
        ->and($problem->reason)->toBe('not a category')
        ->and($problem->input)->toBe(['name' => 'd']);
});

it('tells both the stager and a colleague who approved a queued review how the writing ended', function (bool $ownerless) {
    $stager = qcStager();
    $approver = NotifiableUser::create(['name' => 'Approver', 'email' => 'qc-approver@x.test', 'password' => 'x']);
    RecordingStagedRunConfigurator::$reviewers = [(string) $stager->getKey(), (string) $approver->getKey()];

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($ownerless ? null : $stager)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued(Queued::make()->onCompletion([NotifyOnBatchCompletion::class]));

    $stagerNotifications = $stager->notifications()->count();

    qcApprove($run, $approver);
    $fresh = $run->fresh();

    expect($fresh->status)->toBe(BatchRunStatus::Completed)
        ->and($fresh->meta['staging']['approved_by'])->toBe((string) $approver->getKey())
        ->and($approver->notifications()->count())->toBe(1)
        ->and($stager->notifications()->count())->toBe($ownerless ? 0 : $stagerNotifications + 1);
})->with(['owned run' => false, 'ownerless run' => true]);

it('keeps the failure-report links for the stager, not the colleague who approved', function (bool $ownerless) {
    $stager = qcStager();
    $approver = NotifiableUser::create(['name' => 'Approver', 'email' => 'qc-approver@x.test', 'password' => 'x']);
    RecordingStagedRunConfigurator::$reviewers = [(string) $stager->getKey(), (string) $approver->getKey()];

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => [['identifier' => '1', 'reason' => 'not a category']]]);

    $run = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($ownerless ? null : $stager)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued(Queued::make()->onCompletion([NotifyOnBatchCompletion::class]));

    $stagerBefore = $stager->notifications()->pluck('id')->all();

    qcApprove($run, $approver);

    $actionNames = fn ($notification): array => array_column($notification->data['actions'] ?? [], 'name');

    expect($run->fresh()->failed)->toBe(1)
        ->and($actionNames($approver->notifications()->sole()))->not->toContain('download_failures_csv')
        ->and($actionNames($approver->notifications()->sole()))->not->toContain('download_failures_xlsx');

    if (! $ownerless) {
        $stagerCompletion = $stager->notifications()->whereNotIn('id', $stagerBefore)->sole();
        expect($actionNames($stagerCompletion))->toContain('download_failures_csv', 'download_failures_xlsx');
    }
})->with(['owned run' => false, 'ownerless run' => true]);

it('tells the stager once when they approve their own queued review', function () {
    $user = qcStager();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = qcStageCreate($user, [['name' => 'a']], options: Queued::make()->onCompletion([NotifyOnBatchCompletion::class]));
    $before = $user->notifications()->count();

    qcApprove($run, $user);

    expect($run->fresh()->meta['staging']['approved_by'])->toBe((string) $user->getKey())
        ->and($user->notifications()->count())->toBe($before + 1);
});

it('approves a queued update review through the re-fetched models', function () {
    $user = qcStager();
    $a = SeedCategory::create(['name' => 'a']);
    $b = SeedCategory::create(['name' => 'b']);

    AiGenerator::fake(['records' => [['id' => $a->id, 'description' => 'about a'], ['id' => $b->id, 'description' => 'about b']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->forUser($user)
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name']))
        ->resultsTo(Update::records())
        ->stageQueued();

    qcRefine($run, $user, 1, ['description' => 'all about b']);

    qcApprove($run, $user);

    expect($a->fresh()->description)->toBe('about a')
        ->and($b->fresh()->description)->toBe('all about b')
        ->and($b->fresh()->name)->toBe('b')
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->fresh()->succeeded)->toBe(2);
});

it('approves through a closure handler and tools the configurator restores on the commit job', function () {
    $user = qcStager();
    $received = [];
    $original = 0;

    RecordingStagedRunConfigurator::$configure = function (AiGenerator $generator) use (&$received): AiGenerator {
        return $generator
            ->tools([new LookupTool])
            ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
                $received[] = [$row->index, $row->output, $row->source, $row->runId];
            }));
    };

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(qcVerdictSchema())
        ->tools([new LookupTool])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::using(function () use (&$original): void {
            $original++;
        }))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued();

    qcRefine($run, $user, 2, ['verdict' => 'reconsidered']);
    qcRowAt($run, 0)->exclude();

    RecordingStagedRunConfigurator::$configuredRuns = [];

    qcApprove($run, $user);

    expect($received)->toBe([
        [1, ['verdict' => 'ok'], ['name' => 'b'], $run->id],
        [2, ['verdict' => 'reconsidered'], ['name' => 'c'], $run->id],
    ])
        ->and($original)->toBe(0)
        // The page's rebuild, the pre-claim check and the one commit job.
        ->and(RecordingStagedRunConfigurator::$configuredRuns)->toBe([$run->id, $run->id, $run->id])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->fresh()->succeeded)->toBe(2)
        ->and($run->fresh()->stagedRecords()->count())->toBe(0);
});

it('hands the refined chunks of the staging call size to a bulk handler', function () {
    $user = qcStager();

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'ok-a'], ['_index' => 1, 'verdict' => 'ok-b']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'ok-c']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(qcVerdictSchema())
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::bulk(RecordingChunkHandler::class))
        ->stageQueued();

    qcRefine($run, $user, 1, ['verdict' => 'better-b']);

    qcApprove($run, $user);

    expect(array_map(
        fn (array $rows): array => array_map(fn (RowResult $row): array => [$row->index, $row->output['verdict']], $rows),
        RecordingChunkHandler::$received,
    ))->toBe([
        [[0, 'ok-a'], [1, 'better-b']],
        [[2, 'ok-c']],
    ])
        ->and($run->fresh()->succeeded)->toBe(3);
});

it('writes the staged values as stored, without sanitizing them again', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->sanitize(new StripTagsSanitizer)
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    // As stored: the commit never runs the sanitizer again.
    qcRowAt($run, 0)->forceFill(['proposed' => ['name' => '<b>kept</b>']])->save();

    qcApprove($run, $user);

    expect(SeedCategory::query()->sole()->name)->toBe('<b>kept</b>');
});

it('runs the completion message class of the commit options on the queue', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a']]);

    qcReviewer($run, $user)->commit($run->fresh(), Inline::make()
        ->onCompletion([RecordingHandler::class])
        ->completionMessage(ResultCountCompletionMessage::class));

    expect(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->message)->toBe('1 done, 0 collected');
});

// ── Review Focus 4: one write ────────────────────────────────────

it('writes once when the review is approved twice', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a']]);

    qcApprove($run, $user);

    expect(fn () => qcApprove($run, $user))->toThrow(StagedRunException::class)
        ->and(SeedCategory::query()->count())->toBe(1);
});

it('refuses a second approve while the first is still writing on the queue', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a']]);
    $first = qcReviewer($run, $user);
    $second = qcReviewer($run, $user);

    Bus::fake();

    $first->commit($run->fresh(), AiGenerator::stagedRunOptions($run->fresh()));

    // Loaded before the first claim: the claim itself refuses it.
    $stale = SolarisBatchRun::query()->find($run->id)->forceFill(['status' => BatchRunStatus::Staged]);
    $stale->syncOriginal();

    expect(fn () => $second->commit($stale, AiGenerator::stagedRunOptions($run->fresh())))
        ->toThrow(StagedRunException::class);

    Bus::assertBatchCount(1);
    expect($run->fresh()->status)->toBe(BatchRunStatus::Processing);
});

// ── Dispatch ─────────────────────────────────────────────────────

it('claims the run and dispatches commit jobs over the non-excluded staged rows, on the staging queue', function () {
    $user = qcStager();

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);
    $run = qcStageCreate($user, [['name' => 'a'], ['name' => 'b'], ['name' => 'c']], 2, Queued::on('reviews'));
    qcRowAt($run, 1)->exclude();
    $ids = [qcRowAt($run, 0)->id, qcRowAt($run, 2)->id];

    Bus::fake();

    $result = qcApprove($run, $user);

    expect($result)->toBeInstanceOf(SolarisBatchRun::class)
        ->and($result->status)->toBe(BatchRunStatus::Processing)
        ->and($result->total)->toBe(2)
        ->and($result->meta['staging']['committing'])->toBeTrue()
        ->and($result->meta['staged_total'])->toBe(3)
        ->and(SeedCategory::query()->count())->toBe(0)
        ->and($run->stagedRecords()->count())->toBe(3);

    Bus::assertBatched(fn ($batch) => $batch->name === 'solaris:'.$run->id
        && $batch->jobs->count() === 1
        && $batch->jobs[0] instanceof CommitStagedChunkJob
        && $batch->jobs[0]->stagedIds === $ids
        && $batch->jobs[0]->queue === 'reviews');
});

it('slices the commit jobs by the staged call size, not the approving caller\'s', function () {
    $user = qcStager();
    $rows = array_map(fn (int $i): array => ['name' => 'r'.$i], range(0, 99));

    AiGenerator::fake(['records' => array_map(fn (int $i): array => ['_index' => $i, 'name' => 'R'.$i], range(0, 99)), 'failed' => []]);
    $run = qcStageCreate($user, $rows, 100);

    Bus::fake();

    // A caller configured with another call size: 3 rows per call would make 99-row jobs.
    AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from($rows)->perCall(3))
        ->resultsTo(Create::records())
        ->commit($run->fresh());

    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 1 && count($batch->jobs[0]->stagedIds) === 100);
});

it('keeps an inline-staged run on the inline commit', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records());
    $run = $generator->stageInline();

    Bus::fake();

    $summary = $generator->commit($run);

    expect($summary)->toBeInstanceOf(BatchSummary::class)
        ->and($summary->queued)->toBeFalse()
        ->and(SeedCategory::query()->count())->toBe(1);

    Bus::assertNothingBatched();
});

it('finishes an approve with nothing left to write right away', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a']], options: Queued::make()->onCompletion([RecordingHandler::class]));
    qcRowAt($run, 0)->exclude();

    Bus::fake();

    $result = qcApprove($run, $user);

    Bus::assertNothingBatched();
    expect($result->status)->toBe(BatchRunStatus::Completed)
        ->and($result->total)->toBe(0)
        ->and($run->stagedRecords()->count())->toBe(0)
        ->and(RecordingHandler::$received)->toHaveCount(1);
});

// ── Rejected before the claim ────────────────────────────────────

it('rejects a closure completion message before claiming the run', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a']]);

    Bus::fake();

    expect(fn () => qcReviewer($run, $user)->commit($run->fresh(), Inline::make()->completionMessage(fn (): string => 'done')))
        ->toThrow(InvalidArgumentException::class, 'closure completion message');

    Bus::assertNothingBatched();
    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged);
});

it('leaves the run staged when the workers could not rebuild it', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->resultsTo(Handle::using(fn () => null));

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(qcVerdictSchema())
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued();
    $reviewer = qcReviewer($run, $user);

    RecordingStagedRunConfigurator::$configure = fn (): never => throw new RuntimeException('tenant settings missing');

    Bus::fake();

    expect(fn () => $reviewer->commit($run->fresh(), AiGenerator::stagedRunOptions($run->fresh())))
        ->toThrow(RuntimeException::class, 'tenant settings missing');

    Bus::assertNothingBatched();
    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->count())->toBe(1);
});

// ── A failing write job (spec 59 ruling: Failed, staged rows kept) ──

it('fails the run and keeps its staged rows when a commit job fails', function () {
    $user = qcStager();
    $calls = 0;

    RecordingStagedRunConfigurator::$configure = function (AiGenerator $generator) use (&$calls): AiGenerator {
        $calls++;

        return $generator->resultsTo(Handle::using(fn () => null));
    };

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(qcVerdictSchema())
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    Bus::fake();
    qcApprove($run, $user);

    // The worker cannot rebuild the generator any more.
    RecordingStagedRunConfigurator::$configure = fn (): never => throw new RuntimeException('tenant settings missing');

    Bus::assertBatched(function ($batch) {
        expect(fn () => $batch->jobs[0]->handle())->toThrow(RuntimeException::class, 'tenant settings missing');

        return true;
    });

    (new FinalizeRun($run->id, $run->action_name, hasFailures: true))->handle();
    $fresh = $run->fresh();

    expect($fresh->status)->toBe(BatchRunStatus::Failed)
        ->and($fresh->succeeded)->toBe(0)
        ->and($fresh->failed)->toBe(2)
        ->and($fresh->stagedRecords()->count())->toBe(2)
        ->and(SolarisBatchProblem::query()->orderBy('identifier')->get()->map(fn ($p): array => [$p->identifier, $p->reason, $p->input])->all())->toBe([
            ['0', 'job failed: tenant settings missing', ['name' => 'a']],
            ['1', 'job failed: tenant settings missing', ['name' => 'b']],
        ])
        ->and(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->status)->toBe(BatchRunStatus::Failed);
});

it('flags the rows of a failed commit job as errors', function () {
    $user = qcStager();
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->resultsTo(Handle::using(fn () => null));

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(qcVerdictSchema())
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued();

    Bus::fake();
    qcApprove($run, $user);
    RecordingStagedRunConfigurator::$configure = fn (): never => throw new RuntimeException('tenant settings missing');

    Bus::assertBatched(function ($batch) {
        expect(fn () => $batch->jobs[0]->handle())->toThrow(RuntimeException::class);

        return true;
    });

    $problem = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->sole();

    expect($problem->reason)->toBe('job failed: tenant settings missing')
        ->and($problem->is_error)->toBeTrue();
});

it('fails the run on the sync queue when a commit job throws, writing nothing', function () {
    $user = qcStager();
    $calls = 0;

    RecordingStagedRunConfigurator::$configure = function (AiGenerator $generator) use (&$calls): AiGenerator {
        // Staging job, the page's rebuild, the pre-claim check; then the commit job.
        if (++$calls === 4) {
            throw new RuntimeException('worker broke');
        }

        return $generator->resultsTo(Handle::using(fn () => null));
    };

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(qcVerdictSchema())
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued();

    expect(fn () => qcApprove($run, $user))->toThrow(RuntimeException::class, 'worker broke')
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Failed)
        ->and($run->stagedRecords()->count())->toBe(1);
});

// ── Mode guard ───────────────────────────────────────────────────

it('refuses a commit job against a run that is not committing on the queue', function (Closure $prepare) {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a']]);
    $prepare($run);

    Exceptions::fake();

    (new CommitStagedChunkJob($run->id, [qcRowAt($run, 0)->id]))->handle();

    Exceptions::assertReported(LogicException::class);
    expect(SeedCategory::query()->count())->toBe(0)
        ->and($run->stagedRecords()->count())->toBe(1)
        ->and($run->fresh()->succeeded)->toBe(0)
        ->and($run->fresh()->failed)->toBe(0);
})->with([
    'still staged' => [fn (SolarisBatchRun $run) => null],
    'processing without the committing marker' => [fn (SolarisBatchRun $run) => $run->update(['status' => BatchRunStatus::Processing])],
    'committing but finished' => [fn (SolarisBatchRun $run) => $run->update([
        'status' => BatchRunStatus::Completed,
        'meta' => [...$run->meta, 'staging' => [...$run->meta['staging'], 'committing' => true]],
    ])],
    'staging' => [fn (SolarisBatchRun $run) => $run->update(['status' => BatchRunStatus::Staging])],
]);

it('only writes the staged rows of its own run', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $mine = qcStageCreate($user, [['name' => 'a']]);
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'OTHER']], 'failed' => []]);
    $other = qcStageCreate($user, [['name' => 'o']]);

    Bus::fake();
    qcApprove($mine, $user);

    (new CommitStagedChunkJob($mine->id, [qcRowAt($mine, 0)->id, qcRowAt($other, 0)->id]))->handle();

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['A'])
        ->and($other->stagedRecords()->count())->toBe(1);
});

// ── Fix round 1: only unwritten rows stay staged ─────────────────

/**
 * Stage a, b, c (chunks [a, b], [c]) and make c's chunk throw on commit: its
 * row claims a model type whose table does not exist, so re-fetching it fails.
 */
function qcBreakLastChunk(SolarisBatchRun $run): void
{
    qcRowAt($run, 2)->forceFill(['source_type' => ClosureTestRecord::class, 'source_key' => '1'])->save();

    $meta = $run->fresh()->meta;
    $meta['staging']['source_types'] = [ClosureTestRecord::class];
    $run->fresh()->update(['meta' => $meta]);
}

it('keeps only the unwritten rows staged when a queued commit job throws after its first chunk', function () {
    $user = qcStager();

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);
    $run = qcStageCreate($user, [['name' => 'a'], ['name' => 'b'], ['name' => 'c']], 2);
    qcBreakLastChunk($run);

    Bus::fake();
    qcApprove($run, $user);

    Bus::assertBatched(function ($batch) {
        expect(fn () => $batch->jobs[0]->handle())->toThrow(QueryException::class);

        return true;
    });

    (new FinalizeRun($run->id, $run->action_name, hasFailures: true))->handle();
    $fresh = $run->fresh();

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B'])
        ->and($fresh->status)->toBe(BatchRunStatus::Failed)
        ->and($fresh->total)->toBe(3)
        ->and($fresh->succeeded)->toBe(2)
        ->and($fresh->failed)->toBe(1)
        ->and($fresh->stagedRecords()->pluck('position')->all())->toBe([2])
        ->and(SolarisBatchProblem::query()->sole()->identifier)->toBe('2')
        ->and(SolarisBatchProblem::query()->sole()->reason)->toStartWith('job failed: ');
});

it('keeps only the unwritten rows staged when an inline commit throws after its first chunk', function () {
    $user = qcStager();

    $generator = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records());

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);
    $run = $generator->stageInline();
    qcBreakLastChunk($run);

    expect(fn () => $generator->commit($run->fresh()))->toThrow(QueryException::class)
        ->and(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Failed)
        ->and($run->stagedRecords()->pluck('position')->all())->toBe([2]);
});

it('writes the rows fixed at the claim, even one marked excluded after it', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a']]);

    Bus::fake();
    qcApprove($run, $user);

    // An exclude is refused once the run is claimed…
    qcRowAt($run, 0)->exclude();
    expect(qcRowAt($run, 0)->status)->toBe(StagedRecordStatus::Ready);

    // …and the job does not filter again: the claim fixed what is written.
    qcRowAt($run, 0)->forceFill(['status' => StagedRecordStatus::Excluded])->save();

    Bus::assertBatched(function ($batch) {
        $batch->jobs[0]->handle();

        return true;
    });

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['A'])
        ->and($run->fresh()->succeeded)->toBe(1);
});

it('only excludes or includes a row while its run is staged', function () {
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a'], ['name' => 'b']]);
    qcRowAt($run, 1)->exclude();

    $run->update(['status' => BatchRunStatus::Processing]);

    $ready = qcRowAt($run, 0);
    $excluded = qcRowAt($run, 1);
    $ready->exclude();
    $excluded->include();

    expect($ready->status)->toBe(StagedRecordStatus::Ready)
        ->and($excluded->status)->toBe(StagedRecordStatus::Excluded)
        ->and(qcRowAt($run, 0)->status)->toBe(StagedRecordStatus::Ready)
        ->and(qcRowAt($run, 1)->status)->toBe(StagedRecordStatus::Excluded);
});

it('gives a commit job a timeout below the queue\'s retry_after', function () {
    $job = new CommitStagedChunkJob('run', [1]);

    expect($job->timeout)->toBe(CommitStagedChunkJob::TIMEOUT_SECONDS)
        ->and(CommitStagedChunkJob::TIMEOUT_SECONDS)->toBeLessThan(90);
});

// ── Rejections on approve (spec 62) ──────────────────────────────

it('fails a row a model observer rejects on a queued approve with the reason as written, not reported', function () {
    Exceptions::fake();
    $user = qcStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'Fresh'], ['_index' => 1, 'name' => 'Taken']], 'failed' => []]);
    $run = qcStageCreate($user, [['name' => 'a'], ['name' => 'b']]);

    SeedCategory::creating(function (SeedCategory $category): void {
        if ($category->name === 'Taken') {
            throw RowRejected::because('The category Taken already exists.');
        }
    });

    qcApprove($run, $user);
    $fresh = $run->fresh();

    $problem = SolarisBatchProblem::query()->sole();
    expect($fresh->status)->toBe(BatchRunStatus::Completed)
        ->and($fresh->succeeded)->toBe(1)
        ->and($fresh->failed)->toBe(1)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['Fresh'])
        ->and($problem->reason)->toBe('The category Taken already exists.')
        ->and($problem->is_error)->toBeFalse();
    Exceptions::assertNothingReported();
});
