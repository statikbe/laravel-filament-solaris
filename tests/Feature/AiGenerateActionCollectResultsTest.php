<?php

use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\CollectResultsFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\ResultCountCompletionMessage;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ValueRowHandler;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingHandler::$received = [];
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug');
        $table->timestamps();
    });
    config()->set('filament-solaris.batch_tracking.completion.notify', true);
    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingHandler::$received = [];
    CollectResultsFormComponent::$configure = null;
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** @param  array<string, mixed>  $data */
function runCollectAction(Closure $configure, array $data = []): void
{
    CollectResultsFormComponent::$configure = $configure;

    Livewire::test(CollectResultsFormComponent::class)->callAction('collect', data: $data);
}

/** A sourced createRecords action over two rows. */
function collectImport(AiGenerateAction $action): AiGenerateAction
{
    return $action
        ->forModel(SeedCategory::class)
        ->prompt('Create the records below.')
        ->sourceRecords([['name' => 'A', 'slug' => 'a'], ['name' => 'B', 'slug' => 'b']])
        ->batchSize(10)
        ->createRecords();
}

/** A sourced handler action over two rows (outputSchema `verdict`). */
function collectHandlerAction(AiGenerateAction $action): AiGenerateAction
{
    return $action
        ->prompt('Judge the rows below.')
        ->outputSchema(fn ($s) => ['verdict' => $s->string()->required()])
        ->sourceRecords([['label' => 'A'], ['label' => 'B']])
        ->batchSize(10);
}

function fakeTwoRecords(): void
{
    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a'], ['_index' => 1, 'name' => 'B', 'slug' => 'b']], 'failed' => []],
    ]);
}

function fakeTwoVerdicts(): void
{
    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'bad']], 'failed' => []],
    ]);
}

// ── collectResults() ─────────────────────────────────────────────

it('collects the created records of a tracked createRecords run', function () {
    fakeTwoRecords();

    runCollectAction(fn (AiGenerateAction $a) => collectImport($a)
        ->trackBatchRuns()
        ->collectResults()
        ->onCompletion(RecordingHandler::class));

    $summary = RecordingHandler::$received[0];

    expect(SolarisBatchRun::sole()->results()->count())->toBe(2)
        ->and($summary->results)->toHaveCount(2)
        ->and($summary->results)->each->toBeInstanceOf(SolarisBatchResult::class)
        ->and($summary->results[0]->subject->is(SeedCategory::firstWhere('name', 'A')))->toBeTrue()
        ->and($summary->resultsTruncated)->toBeFalse();
});

it('collects the updated records of an updateRecords run', function () {
    $one = SeedCategory::create(['name' => 'x', 'slug' => 'x']);

    AiGenerateAction::fakeEach([
        ['records' => [['id' => $one->id, 'name' => 'X2', 'slug' => 'x2']], 'failed' => []],
    ]);

    runCollectAction(fn (AiGenerateAction $a) => $a
        ->forModel(SeedCategory::class)
        ->prompt('Update the records below.')
        ->sourceRecords(fn () => SeedCategory::all())
        ->updateRecords()
        ->collectResults()
        ->onCompletion(RecordingHandler::class));

    $results = RecordingHandler::$received[0]->results;

    expect($results)->toHaveCount(1)
        ->and($results[0])->toBeInstanceOf(CollectedResult::class)
        ->and($results[0]->subject->is($one))->toBeTrue();
});

it('collects the created records of a from-scratch createRecords run', function () {
    AiGenerateAction::fake([
        'records' => [['_index' => 0, 'name' => 'P1', 'slug' => 'p1'], ['_index' => 1, 'name' => 'P2', 'slug' => 'p2']],
        'failed' => [],
    ]);

    runCollectAction(fn (AiGenerateAction $a) => $a
        ->prompt('Generate categories.')
        ->forModel(SeedCategory::class)
        ->count(2)
        ->createRecords()
        ->collectResults()
        ->onCompletion(RecordingHandler::class));

    $results = RecordingHandler::$received[0]->results;

    expect($results)->toHaveCount(2)
        ->and($results[1]->subject->name)->toBe('P2');
});

it('collects a per-row handler closure return value', function () {
    fakeTwoVerdicts();

    runCollectAction(fn (AiGenerateAction $a) => collectHandlerAction($a)
        ->handleUsing(fn (array $output, mixed $source) => ['label' => $source['label'], 'verdict' => $output['verdict']])
        ->collectResults()
        ->onCompletion(RecordingHandler::class));

    $results = RecordingHandler::$received[0]->results;

    expect($results)->toHaveCount(2)
        ->and($results[0]->value)->toBe(['label' => 'A', 'verdict' => 'ok'])
        ->and($results[1]->value)->toBe(['label' => 'B', 'verdict' => 'bad']);
});

it('collects a per-chunk handler return value spread over its rows', function () {
    fakeTwoVerdicts();

    runCollectAction(fn (AiGenerateAction $a) => collectHandlerAction($a)
        ->handleChunkUsing(fn (array $rows) => array_map(fn (RowResult $row) => $row->output['verdict'], $rows))
        ->collectResults()
        ->onCompletion(RecordingHandler::class));

    $results = RecordingHandler::$received[0]->results;

    expect($results)->toHaveCount(2)
        ->and($results[0]->value)->toBe('ok')
        ->and($results[1]->value)->toBe('bad');
});

it('collects nothing by default', function () {
    fakeTwoRecords();

    runCollectAction(fn (AiGenerateAction $a) => collectImport($a)
        ->trackBatchRuns()
        ->onCompletion(RecordingHandler::class));

    expect(RecordingHandler::$received[0]->results)->toBe([])
        ->and(SolarisBatchResult::count())->toBe(0);
});

it('collects nothing with collectResults(false)', function () {
    fakeTwoRecords();

    runCollectAction(fn (AiGenerateAction $a) => collectImport($a)
        ->collectResults()
        ->collectResults(false)
        ->onCompletion(RecordingHandler::class));

    expect(RecordingHandler::$received[0]->results)->toBe([]);
});

it('collects the results of a queued run', function () {
    fakeTwoVerdicts();

    runCollectAction(fn (AiGenerateAction $a) => collectHandlerAction($a)
        ->handleUsing(ValueRowHandler::class)
        ->queued()
        ->collectResults()
        ->onCompletion(RecordingHandler::class));

    expect(SolarisBatchRun::sole()->results()->count())->toBe(2)
        ->and(RecordingHandler::$received[0]->results)->toHaveCount(2)
        ->and(RecordingHandler::$received[0]->results[1]->value)->toBe(['index' => 1, 'output' => ['verdict' => 'bad']]);
});

it('ignores collectResults on the single-call path', function () {
    AiGenerateAction::fake(['verdict' => 'fine']);
    $handled = null;

    runCollectAction(function (AiGenerateAction $a) use (&$handled) {
        return $a
            ->prompt('Judge it.')
            ->outputSchema(fn ($s) => ['verdict' => $s->string()->required()])
            ->handleUsing(function (array $data) use (&$handled) {
                $handled = $data;
            })
            ->collectResults()
            ->completionMessage(fn () => 'never used');
    });

    expect($handled)->toBe(['verdict' => 'fine'])
        ->and(SolarisBatchRun::count())->toBe(0)
        ->and(SolarisBatchResult::count())->toBe(0);
});

// ── completionMessage() ──────────────────────────────────────────

it('evaluates a completionMessage closure with summary, results and userInput injections', function () {
    fakeTwoVerdicts();
    $seen = null;

    runCollectAction(function (AiGenerateAction $a) use (&$seen) {
        return collectHandlerAction($a)
            ->handleUsing(fn (array $output) => $output['verdict'])
            ->collectResults()
            ->onCompletion([RecordingHandler::class, NotifyOnBatchCompletion::class])
            ->completionMessage(function (BatchSummary $summary, array $results, array $userInput) use (&$seen): string {
                $seen = compact('summary', 'results', 'userInput');

                return count(array_filter($results, fn ($r) => $r->value === 'bad')).' need attention ('.$userInput['note'].')';
            });
    }, ['note' => 'review']);

    expect($seen['summary']->succeeded)->toBe(2)
        ->and($seen['results'])->toHaveCount(2)
        ->and($seen['userInput'])->toMatchArray(['note' => 'review'])
        ->and(RecordingHandler::$received[0]->message)->toBe('1 need attention (review)');

    Notification::assertNotified('1 need attention (review)');
});

it('injects the summary by type under any parameter name', function () {
    fakeTwoRecords();

    runCollectAction(fn (AiGenerateAction $a) => collectImport($a)
        ->onCompletion(RecordingHandler::class)
        ->completionMessage(fn (BatchSummary $run) => "{$run->succeeded} imported"));

    expect(RecordingHandler::$received[0]->message)->toBe('2 imported');
});

it('keeps the default title when the completionMessage closure returns null', function () {
    fakeTwoRecords();

    runCollectAction(fn (AiGenerateAction $a) => collectImport($a)
        ->onCompletion(RecordingHandler::class)
        ->completionMessage(fn () => null));

    expect(RecordingHandler::$received[0]->message)->toBeNull();
});

it('forwards a CompletionMessage class inline', function () {
    fakeTwoRecords();

    runCollectAction(fn (AiGenerateAction $a) => collectImport($a)
        ->collectResults()
        ->onCompletion(RecordingHandler::class)
        ->completionMessage(ResultCountCompletionMessage::class));

    expect(RecordingHandler::$received[0]->message)->toBe('2 done, 2 collected');
});

it('forwards a CompletionMessage class to a queued run', function () {
    fakeTwoVerdicts();

    runCollectAction(fn (AiGenerateAction $a) => collectHandlerAction($a)
        ->handleUsing(ValueRowHandler::class)
        ->queued()
        ->collectResults()
        ->onCompletion(RecordingHandler::class)
        ->completionMessage(ResultCountCompletionMessage::class));

    expect(SolarisBatchRun::sole()->meta['completionMessage'])->toBe(ResultCountCompletionMessage::class)
        ->and(RecordingHandler::$received[0]->message)->toBe('2 done, 2 collected');
});

it('rejects a completionMessage closure on a queued run', function () {
    fakeTwoVerdicts();

    expect(fn () => runCollectAction(fn (AiGenerateAction $a) => collectHandlerAction($a)
        ->handleUsing(ValueRowHandler::class)
        ->queued()
        ->completionMessage(fn () => 'x')))
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure completionMessage to the worker');

    expect(SolarisBatchRun::count())->toBe(0);
});

it('rejects a completionMessage string that is not a CompletionMessage class', function () {
    expect(fn () => AiGenerateAction::make('x')->completionMessage(SeedCategory::class))
        ->toThrow(InvalidArgumentException::class, 'AiGenerateAction: ->completionMessage() expects a Closure or a class implementing');
});
