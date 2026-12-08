<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\BatchReportFormat;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\LookupTool;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
    RecordingHandler::$received = [];
    RecordingRowHandler::reset();
    RecordingStagedRunConfigurator::reset();
    StagedRunReviewUrl::resolveUsing(null);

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
    config()->set('filament-solaris.batch_tracking.completion.notify', true);
});

afterEach(function () {
    AiGeneratorFake::reset();
    StagedRunReviewUrl::resolveUsing(null);
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function queuedStager(): NotifiableUser
{
    return NotifiableUser::create(['name' => 'Stager', 'email' => 'stager@x.test', 'password' => 'x']);
}

/**
 * @return array<int, array{position: int, status: string, source: mixed, proposed: mixed, reason: ?string}>
 */
function queuedStagedRows(SolarisBatchRun $run): array
{
    return $run->stagedRecords()->orderBy('position')->get()
        ->map(fn (SolarisStagedRecord $row): array => [
            'position' => $row->position,
            'status' => $row->status->value,
            'source' => $row->source,
            'proposed' => $row->proposed,
            'reason' => $row->reason,
        ])
        ->all();
}

/**
 * The stager's notifications, as [title, action urls].
 *
 * @return array<int, array{0: string, 1: array<int, string>}>
 */
function stagerNotifications(NotifiableUser $user): array
{
    return $user->fresh()->notifications()->get()
        ->map(fn ($n): array => [$n->data['title'], collect($n->data['actions'] ?? [])->pluck('url')->filter()->values()->all()])
        ->all();
}

function stageQueuedVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

// ── End to end on the sync queue ─────────────────────────────────

it('stages a batched create run on the queue instead of writing it, and tells the stager', function () {
    $user = queuedStager();

    AiGenerator::fakeEach([
        ['records' => [['_index' => 1, 'name' => 'B'], ['_index' => 0, 'name' => 'A', 'slug' => 'not in the schema']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Upper-case them.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    $fresh = $run->fresh();

    expect($run)->toBeInstanceOf(SolarisBatchRun::class)
        ->and($fresh->status)->toBe(BatchRunStatus::Staged)
        ->and($fresh->finished_at)->toBeNull()
        ->and($fresh->total)->toBe(3)
        ->and($fresh->succeeded)->toBe(0)
        ->and($fresh->failed)->toBe(0)
        ->and(SeedCategory::query()->count())->toBe(0)
        ->and(queuedStagedRows($run))->toBe([
            ['position' => 0, 'status' => 'ready', 'source' => ['name' => 'a'], 'proposed' => ['name' => 'A'], 'reason' => null],
            ['position' => 1, 'status' => 'ready', 'source' => ['name' => 'b'], 'proposed' => ['name' => 'B'], 'reason' => null],
            ['position' => 2, 'status' => 'ready', 'source' => ['name' => 'c'], 'proposed' => ['name' => 'C'], 'reason' => null],
        ])
        ->and($fresh->meta['staging'])->toBe(['columns' => ['name'], 'source_types' => [], 'identified_by' => 'position', 'mode' => 'queued'])
        ->and($fresh->meta['review']['config'])->toBeString()
        ->and($fresh->meta['completionHandlers'])->toBe([RecordingHandler::class])
        // The completion handlers wait for the approve.
        ->and(RecordingHandler::$received)->toBe([])
        ->and(stagerNotifications($user))->toBe([['Your review is ready: 3 rows to review.', []]]);

    AiGenerator::assertCalledTimes(2);
});

it('stages a batched update with each row\'s identity and context at its run-wide position', function () {
    $models = collect(['a', 'b', 'c'])->map(fn (string $name) => SeedCategory::create(['name' => $name, 'slug' => 'slug-'.$name]));
    [$a, $b, $c] = $models->all();

    AiGenerator::fakeEach([
        ['records' => [['id' => $b->id, 'description' => 'about b']], 'failed' => [['identifier' => (string) $a->id, 'reason' => 'unsure']]],
        ['records' => [['id' => $c->id, 'description' => 'about c']], 'failed' => [['identifier' => '999', 'reason' => 'made up']]],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name'])->perCall(2))
        ->resultsTo(Update::records())
        ->stageQueued();

    expect(queuedStagedRows($run))->toBe([
        ['position' => 0, 'status' => 'failed', 'source' => ['name' => 'a'], 'proposed' => null, 'reason' => 'unsure'],
        ['position' => 1, 'status' => 'ready', 'source' => ['name' => 'b'], 'proposed' => ['description' => 'about b'], 'reason' => null],
        ['position' => 2, 'status' => 'ready', 'source' => ['name' => 'c'], 'proposed' => ['description' => 'about c'], 'reason' => null],
        ['position' => 3, 'status' => 'failed', 'source' => null, 'proposed' => null, 'reason' => 'made up'],
    ])
        ->and($run->stagedRecords()->orderBy('position')->get()->map->sourceIdentity()->all())->toBe([
            [SeedCategory::class, (string) $a->id],
            [SeedCategory::class, (string) $b->id],
            [SeedCategory::class, (string) $c->id],
            null,
        ])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SeedCategory::query()->whereNotNull('description')->count())->toBe(0);
});

it('stages AI failures and a failed chunk, and counts them in the ready notification', function () {
    $user = queuedStager();

    EchoGeneratorFake::using(function (array $rows): array {
        if ($rows[0]['name'] === 'c') {
            throw new RuntimeException('provider down');
        }

        return ['records' => [['_index' => 1, 'name' => 'B']], 'failed' => [['identifier' => '0', 'reason' => 'unsure']]];
    });

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageQueued();

    $rows = queuedStagedRows($run);

    expect(array_column($rows, 'status'))->toBe(['failed', 'ready', 'failed'])
        ->and($rows[0]['reason'])->toBe('unsure')
        ->and($rows[2]['reason'])->toContain('provider down')
        ->and($rows[2]['source'])->toBe(['name' => 'c'])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        // Staged failures stay on the staged rows; the failure counts and report belong to the approve.
        ->and(SolarisBatchProblem::query()->count())->toBe(0)
        ->and(stagerNotifications($user))->toBe([['Your review is ready: 1 rows to review, 2 failed.', []]]);
});

it('stages a one-call-per-row Handle run without calling the handler', function () {
    EchoGeneratorFake::using(fn (array $rows): array => $rows[0]['name'] === 'b'
        ? throw new RuntimeException('rate limited')
        : ['verdict' => 'ok-'.$rows[0]['name']]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(stageQueuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->onePerCall())
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->stageQueued();

    expect(RecordingRowHandler::$received)->toBe([])
        ->and(queuedStagedRows($run))->toBe([
            ['position' => 0, 'status' => 'ready', 'source' => ['name' => 'a'], 'proposed' => ['verdict' => 'ok-a'], 'reason' => null],
            ['position' => 1, 'status' => 'failed', 'source' => ['name' => 'b'], 'proposed' => null, 'reason' => 'AI call error: rate limited'],
            ['position' => 2, 'status' => 'ready', 'source' => ['name' => 'c'], 'proposed' => ['verdict' => 'ok-c'], 'reason' => null],
        ])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged);
});

it('stages a row whose files cannot be resolved as failed, without dispatching it', function () {
    EchoGeneratorFake::using(fn (array $rows): array => ['name' => strtoupper($rows[0]['name'])]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall()->attachments(
            fn (array $row): array => $row['name'] === 'b' ? throw new RuntimeException('file gone') : [],
        ))
        ->resultsTo(Create::records())
        ->stageQueued();

    expect(queuedStagedRows($run))->toBe([
        ['position' => 0, 'status' => 'ready', 'source' => ['name' => 'a'], 'proposed' => ['name' => 'A'], 'reason' => null],
        ['position' => 1, 'status' => 'failed', 'source' => ['name' => 'b'], 'proposed' => null, 'reason' => 'attachments error: file gone'],
    ])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(SolarisBatchProblem::query()->count())->toBe(0);

    AiGenerator::assertCalledTimes(1);
});

it('stages a one-call-per-row update with each row\'s identity', function () {
    $models = collect(['a', 'b'])->map(fn (string $name) => SeedCategory::create(['name' => $name]));

    EchoGeneratorFake::using(fn (array $rows): array => ['description' => 'about '.$rows[0]['name']]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name'])->onePerCall())
        ->resultsTo(Update::records())
        ->stageQueued();

    expect(queuedStagedRows($run))->toBe([
        ['position' => 0, 'status' => 'ready', 'source' => ['name' => 'a'], 'proposed' => ['description' => 'about a'], 'reason' => null],
        ['position' => 1, 'status' => 'ready', 'source' => ['name' => 'b'], 'proposed' => ['description' => 'about b'], 'reason' => null],
    ])
        ->and($run->stagedRecords()->orderBy('position')->get()->map->sourceIdentity()->all())
        ->toBe([[SeedCategory::class, (string) $models[0]->id], [SeedCategory::class, (string) $models[1]->id]])
        ->and($models[0]->fresh()->description)->toBeNull();
});

it('stages a from-scratch run, learning its total from the staged rows', function () {
    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'Birds'], ['_index' => 1, 'name' => 'Fish']],
        'failed' => [['identifier' => '0', 'reason' => 'ran out of ideas']],
    ]);

    $run = AiGenerator::make()
        ->prompt('Invent garden categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::generate(3))
        ->resultsTo(Create::records())
        ->stageQueued();

    expect(queuedStagedRows($run))->toBe([
        ['position' => 0, 'status' => 'ready', 'source' => null, 'proposed' => ['name' => 'Birds'], 'reason' => null],
        ['position' => 1, 'status' => 'ready', 'source' => null, 'proposed' => ['name' => 'Fish'], 'reason' => null],
        ['position' => 2, 'status' => 'failed', 'source' => null, 'proposed' => null, 'reason' => 'ran out of ideas'],
    ])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->fresh()->total)->toBe(3)
        ->and(SeedCategory::query()->count())->toBe(0);
});

it('applies a class sanitizer on the worker', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => '<b>A</b>']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->sanitize(new StripTagsSanitizer)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    expect(queuedStagedRows($run)[0]['proposed'])->toBe(['name' => 'A']);
});

// ── The configurator on the worker ───────────────────────────────

it('restores the configurator\'s tools, closure sanitizer and closure handler on the worker', function () {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator
        ->tools([new LookupTool])
        ->sanitize(fn (string $value): string => strtoupper($value))
        ->resultsTo(Handle::using(fn (RowResult $row) => null));

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'fine']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'meh']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(stageQueuedVerdictSchema())
        ->tools([new LookupTool])
        ->sanitize(fn (string $value): string => strtoupper($value))
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::using(fn (RowResult $row) => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageQueued();

    expect(RecordingStagedRunConfigurator::$configuredRuns)->toBe([$run->id, $run->id])
        ->and(array_column(queuedStagedRows($run), 'proposed'))->toBe([['verdict' => 'OK'], ['verdict' => 'FINE'], ['verdict' => 'MEH']])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => collect($prompt->tools ?? [...$prompt->agent->tools()])
        ->contains(fn ($tool) => $tool instanceof LookupTool));
});

it('sends no tools on the worker when the generator has none', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    AiGenerator::make()
        ->prompt('Check.')
        ->schema(stageQueuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->stageQueued();

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => collect($prompt->tools ?? [...$prompt->agent->tools()])->isEmpty());
});

// ── The ready notification ───────────────────────────────────────

it('links the ready notification to the review page when a URL resolves', function () {
    $user = queuedStager();
    StagedRunReviewUrl::resolveUsing(fn (SolarisBatchRun $run): string => 'https://app.test/reviews/'.$run->id);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    expect(stagerNotifications($user))->toBe([['Your review is ready: 1 rows to review.', ['https://app.test/reviews/'.$run->id]]]);
});

it('announces a staged review even when batch completion notifications are off', function () {
    config()->set('filament-solaris.batch_tracking.completion.notify', false);
    $user = queuedStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    expect(stagerNotifications($user))->toBe([['Your review is ready: 1 rows to review.', []]]);
});

it('sends no review notification when review notifications are off', function () {
    config()->set('filament-solaris.batch_tracking.review.notify', false);
    $user = queuedStager();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and(stagerNotifications($user))->toBe([]);
});

// ── Failure ──────────────────────────────────────────────────────

it('fails the run instead of announcing a review when every row failed with an error', function () {
    $user = queuedStager();

    EchoGeneratorFake::using(fn (array $rows): array => throw new RuntimeException('credit balance is too low'));

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageQueued();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Failed)
        ->and($run->fresh()->failed)->toBe(3)
        ->and(stagerNotifications($user))->toBe([[
            'Preparing the review failed — 3 of 3 rows could not be prepared.',
            [BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Csv), BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Xlsx)],
        ]]);
});

it('fails the run when a staging job fails', function () {
    RecordingStagedRunConfigurator::$configure = fn (): never => throw new RuntimeException('tenant settings missing');

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(stageQueuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->reviewUsing(RecordingStagedRunConfigurator::class);

    expect(fn () => $generator->stageQueued())->toThrow(RuntimeException::class, 'tenant settings missing');

    $run = SolarisBatchRun::query()->sole();

    expect($run->status)->toBe(BatchRunStatus::Failed)
        ->and($run->finished_at)->not->toBeNull();

    AiGenerator::assertNotCalled();
});

it('finalises a failed staging run as Failed with the failure report, and no completion handlers', function () {
    $user = queuedStager();
    // Only the chunk jobs: the notification still goes out (Filament queues it).
    Bus::fake([ProcessChunkJob::class]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->stageQueued(Queued::make()->onCompletion([RecordingHandler::class]));

    // What a failing job leaves behind: its rows recorded as failed.
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '0', 'reason' => 'job failed: boom']);
    $run->increment('failed');
    // ...and what another chunk staged before: an AI failure, and a ready row.
    $run->stagedRecords()->create(['position' => 1, 'source' => ['name' => 'b'], 'status' => 'failed', 'reason' => 'unsure']);
    $run->stagedRecords()->create(['position' => 2, 'source' => ['name' => 'c'], 'proposed' => ['name' => 'C'], 'status' => 'ready']);

    (new FinalizeRun($run->id, $run->action_name, hasFailures: true))->handle();

    $problems = SolarisBatchProblem::query()->where('batch_run_id', $run->id)->orderBy('id')->get();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Failed)
        ->and($run->fresh()->finished_at)->not->toBeNull()
        ->and($run->fresh()->failed)->toBe(2)
        // The failure report lists the staged failure too, so it matches the counts.
        ->and($problems->map(fn ($p) => [$p->identifier, $p->reason])->all())->toBe([['0', 'job failed: boom'], ['1', 'unsure']])
        ->and($problems[1]->input)->toBe(['name' => 'b'])
        ->and(RecordingHandler::$received)->toBe([])
        ->and(stagerNotifications($user))->toBe([[
            'Preparing the review failed — 2 of 2 rows could not be prepared.',
            [BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Csv), BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Xlsx)],
        ]]);
});

it('flags a failed chunk\'s staged rows as errors and the AI\'s own failures not, and keeps the flags in the failure report of a failed staging', function () {
    $user = queuedStager();

    EchoGeneratorFake::using(function (array $rows): array {
        if ($rows[0]['name'] === 'c') {
            throw new RuntimeException('provider at 10.0.0.7 down');
        }

        return ['records' => [['_index' => 1, 'name' => 'B']], 'failed' => [['identifier' => '0', 'reason' => 'unsure']]];
    });

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->forUser($user)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageQueued();

    $flags = $run->stagedRecords()->orderBy('position')->pluck('is_error')->map(fn ($flag): bool => (bool) $flag)->all();

    expect($flags)->toBe([false, false, true]);

    // Had the staging failed, its staged failures become problems with their flags.
    $run->fresh()->update(['status' => BatchRunStatus::Staging]);
    (new FinalizeRun($run->id, $run->action_name, hasFailures: true))->handle();

    expect(SolarisBatchProblem::query()->where('batch_run_id', $run->id)->orderBy('identifier')->get()->map(fn ($p): array => [$p->identifier, $p->is_error])->all())
        ->toBe([['0', false], ['2', true]]);
});

it('does nothing when a staging job runs against a run no longer staging', function (BatchRunStatus $status) {
    Bus::fake([ProcessChunkJob::class]);
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    $run->update(['status' => $status]);

    Bus::assertBatched(fn ($batch) => $batch->jobs->each(fn (ProcessChunkJob $job) => $job->handle()) !== null);

    expect($run->stagedRecords()->count())->toBe(0)
        ->and($run->fresh()->status)->toBe($status);

    AiGenerator::assertNotCalled();
})->with([BatchRunStatus::Discarded, BatchRunStatus::Failed]);

it('refuses a write job against a run that is staging', function () {
    Bus::fake([ProcessChunkJob::class]);
    Exceptions::fake();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    Bus::assertBatched(function ($batch) {
        $job = $batch->jobs->first();
        // The same job, without the staging flag: it would write to the destination.
        (new ProcessChunkJob(
            new BatchRunConfig(...[...get_object_vars($job->config), 'staging' => false]),
            $job->prompt,
            $job->rowDescriptors,
        ))->handle();

        return true;
    });

    expect(SeedCategory::query()->count())->toBe(0)
        ->and($run->stagedRecords()->count())->toBe(0)
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staging);

    AiGenerator::assertNotCalled();
    Exceptions::assertReported(LogicException::class);
});

it('fails a cancelled staging run', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageQueued();

    (new FinalizeRun($run->id, $run->action_name, cancelled: true))->handle();

    expect($run->fresh()->status)->toBe(BatchRunStatus::Failed);
});

// ── Dispatch ─────────────────────────────────────────────────────

it('returns the run in Staging and dispatches staging chunk jobs', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->eventSource('stage-queued')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->stageQueued(Queued::on('reviews'));

    expect($run->status)->toBe(BatchRunStatus::Staging)
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staging)
        ->and($run->total)->toBe(3)
        ->and($run->fresh()->meta['staging']['columns'])->toBe(['name']);

    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 2
        && $batch->jobs->every(fn ($job) => $job instanceof ProcessChunkJob && $job->config->staging && $job->config->queue === 'reviews' && $job->config->sanitizers === null)
        && $batch->jobs[1]->chunkOffset === 2
        // Row data only travels inside the described source.
        && $batch->jobs[0]->rowDescriptors === [
            ['_staged' => ['source' => ['name' => 'a'], 'type' => null, 'key' => null]],
            ['_staged' => ['source' => ['name' => 'b'], 'type' => null, 'key' => null]],
        ]);
});

// ── Rejections: before any run row, dispatch or AI call ──────────

it('rejects a generator with closures and no configurator before any run row, dispatch or AI call', function (Closure $configure, string $part) {
    Bus::fake();
    AiGenerator::fake(['records' => [], 'failed' => []]);

    $generator = $configure(AiGenerator::make()
        ->prompt('Check.')
        ->schema(stageQueuedVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']])));

    expect(fn () => $generator->stageQueued())
        ->toThrow(InvalidArgumentException::class, $part)
        ->and(fn () => $generator->stageQueued())
        ->toThrow(InvalidArgumentException::class, '->reviewUsing(')
        ->and(SolarisBatchRun::query()->count())->toBe(0);

    Bus::assertNothingBatched();
    AiGenerator::assertNotCalled();
})->with([
    'closure handler' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(fn () => null)), 'a closure handler'],
    'closure sanitizer' => [fn (AiGenerator $g) => $g->sanitize(fn (string $v): string => $v)->resultsTo(Handle::using(RecordingRowHandler::class)), 'a closure sanitizer'],
    'tools' => [fn (AiGenerator $g) => $g->tools([new LookupTool])->resultsTo(Handle::using(RecordingRowHandler::class)), 'tools'],
    'closure prompt over rows' => [fn (AiGenerator $g) => $g->prompt(fn (array $rows): string => 'x')->resultsTo(Handle::using(RecordingRowHandler::class)), 'a closure prompt'],
]);

it('rejects what nothing can rebuild, even with a configurator', function (Closure $stage, string $part) {
    Bus::fake();
    AiGenerator::fake(['records' => [], 'failed' => []]);

    expect(fn () => $stage(AiGenerator::make()
        ->prompt('Check.')
        ->schema(stageQueuedVerdictSchema())
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->reviewUsing(RecordingStagedRunConfigurator::class)))
        ->toThrow(InvalidArgumentException::class, $part)
        ->and(SolarisBatchRun::query()->count())->toBe(0);

    Bus::assertNothingBatched();
    AiGenerator::assertNotCalled();
})->with([
    'closure completion message' => [
        fn (AiGenerator $g) => $g->inputRows(Rows::from([['name' => 'a']]))->stageQueued(Queued::make()->completionMessage(fn () => 'done')),
        'a closure completionMessage',
    ],
    'per-row attachments on a Handle' => [
        fn (AiGenerator $g) => $g->inputRows(Rows::from([['name' => 'a']])->onePerCall()->attachments(fn () => []))->stageQueued(),
        'per-row attachments on a Handle destination',
    ],
    'a sanitizer that does not serialise' => [
        fn (AiGenerator $g) => $g->inputRows(Rows::from([['name' => 'a']]))->sanitize(new class implements Sanitizer
        {
            public Closure $inner;

            public function __construct()
            {
                $this->inner = fn (string $v): string => $v;
            }

            public function sanitize(string $value): string
            {
                return ($this->inner)($value);
            }
        })->stageQueued(),
        'a config that cannot be stored',
    ],
]);

it('rejects staging a single call on the queue', function () {
    expect(fn () => AiGenerator::make()->prompt('x')->schema(stageQueuedVerdictSchema())->stageQueued())
        ->toThrow(InvalidArgumentException::class, '->stageQueued() needs ->resultsTo(')
        ->and(SolarisBatchRun::query()->count())->toBe(0);
});
