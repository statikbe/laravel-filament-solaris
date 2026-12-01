<?php

use Filament\Notifications\Notification;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\ResultCountCompletionMessage;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingCompletionMessage;
use Statikbe\FilamentSolaris\Tests\Fixtures\ValueRowHandler;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingHandler::$received = [];

    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    config()->set('filament-solaris.batch_tracking.completion.notify', true);
    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingHandler::$received = [];
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

/** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
function messageVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

/** An inline run of three rows through a collecting value handler. */
function messageGenerator(): AiGenerator
{
    return AiGenerator::make()
        ->eventSource('completion-message')
        ->schema(messageVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']]))
        ->resultsTo(Handle::using(fn (RowResult $row): array => ['verdict' => $row->output['verdict']])->collectResults())
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => array_map(fn (int $i): array => ['_index' => $i, 'verdict' => 'ok-'.$batch[$i]['name']], array_keys($batch)),
            'failed' => [],
        ]));
}

function messageQueuedRun(Queued $options): SolarisBatchRun
{
    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'x'], ['_index' => 1, 'verdict' => 'y']], 'failed' => []],
    ]);

    return AiGenerator::make()
        ->eventSource('completion-message-queued')
        ->schema(messageVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(ValueRowHandler::class)->collectResults())
        ->runQueued($options->onCompletion([RecordingHandler::class]));
}

// ── Inline ───────────────────────────────────────────────────────

it('calls an inline Closure with the summary and its results and uses the message as the title', function () {
    $seen = null;

    $summary = messageGenerator()->runInline(Inline::make()
        ->onCompletion([RecordingHandler::class, NotifyOnBatchCompletion::class])
        ->completionMessage(function (BatchSummary $summary, array $results) use (&$seen): string {
            $seen = [$summary->succeeded, $results];

            return count($results).' verdicts ready';
        }));

    expect($seen[0])->toBe(3)
        ->and($seen[1])->toHaveCount(3)
        ->and($seen[1])->each->toBeInstanceOf(CollectedResult::class)
        ->and($seen[1][2]->value)->toBe(['verdict' => 'ok-c'])
        ->and($summary->message)->toBe('3 verdicts ready')
        ->and(RecordingHandler::$received[0]->message)->toBe('3 verdicts ready');

    Notification::assertNotified('3 verdicts ready');
});

it('resolves an inline CompletionMessage class from the container', function () {
    $summary = messageGenerator()->runInline(Inline::make()
        ->onCompletion([RecordingHandler::class])
        ->completionMessage(ResultCountCompletionMessage::class));

    expect($summary->message)->toBe('3 done, 3 collected')
        ->and(RecordingHandler::$received[0]->message)->toBe('3 done, 3 collected');
});

it('keeps the default title when the message is null or empty', function (?string $returned) {
    $summary = messageGenerator()->runInline(Inline::make()
        ->onCompletion([NotifyOnBatchCompletion::class])
        ->completionMessage(fn (): ?string => $returned));

    expect($summary->message)->toBeNull();

    Notification::assertNotified(filament_solaris_trans('notifications.batch_completed', ['count' => 3]));
})->with([
    'null' => [null],
    'empty' => [''],
]);

it('uses a Stringable returned by the message as the title', function () {
    $summary = messageGenerator()->runInline(Inline::make()
        ->onCompletion([RecordingHandler::class])
        ->completionMessage(fn () => str('done')->upper()));

    expect($summary->message)->toBe('DONE')
        ->and(RecordingHandler::$received[0]->message)->toBe('DONE');
});

it('has no message without completionMessage()', function () {
    $summary = messageGenerator()->runInline(Inline::make()->onCompletion([RecordingHandler::class]));

    expect($summary->message)->toBeNull()
        ->and(RecordingHandler::$received[0]->message)->toBeNull();
});

it('reports a throwing message and keeps the default title, still running the handlers', function () {
    Exceptions::fake();

    $summary = messageGenerator()->runInline(Inline::make()
        ->onCompletion([RecordingHandler::class, NotifyOnBatchCompletion::class])
        ->completionMessage(fn (): string => throw new RuntimeException('message boom')));

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'message boom');

    expect($summary->message)->toBeNull()
        ->and(RecordingHandler::$received)->toHaveCount(1);

    Notification::assertNotified(filament_solaris_trans('notifications.batch_completed', ['count' => 3]));
});

it('resolves the message on a tracked inline run too', function () {
    $summary = messageGenerator()->runInline(Inline::make()
        ->track()
        ->onCompletion([RecordingHandler::class])
        ->completionMessage(ResultCountCompletionMessage::class));

    expect($summary->message)->toBe('3 done, 3 collected')
        ->and(SolarisBatchRun::find($summary->runId)->meta)->not->toHaveKey('completionMessage');
});

// ── Queued ───────────────────────────────────────────────────────

it('stores the message class in the run meta and resolves it on the worker', function () {
    $run = messageQueuedRun(Queued::make()->completionMessage(ResultCountCompletionMessage::class));

    expect($run->refresh()->meta['completionMessage'])->toBe(ResultCountCompletionMessage::class)
        ->and(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->message)->toBe('2 done, 2 collected');
});

it('writes no completionMessage meta key without a message', function () {
    $run = messageQueuedRun(Queued::make());

    expect($run->refresh()->meta)->not->toHaveKey('completionMessage')
        ->and(RecordingHandler::$received[0]->message)->toBeNull();
});

it('reports a throwing message class on the worker and keeps the default title', function () {
    Exceptions::fake();

    messageQueuedRun(Queued::make()->completionMessage(ThrowingCompletionMessage::class));

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'message boom');

    expect(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->message)->toBeNull();
});

it('rejects a closure completion message on runQueued()', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->eventSource('q-closure-message')
        ->schema(messageVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued(Queued::make()->completionMessage(fn (): string => 'done')))
        ->toThrow(RuntimeException::class, 'AiGenerator ->runQueued() cannot serialise a closure completionMessage to the worker — use a class implementing CompletionMessage, or run inline.');

    Bus::assertNothingBatched();
    expect(SolarisBatchRun::count())->toBe(0);
});

it('reports a closure retryWhen before a closure completion message', function () {
    Bus::fake();

    expect(fn () => AiGenerator::make()
        ->schema(messageVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class)->tries(2)->retryWhen(fn (Throwable $e): bool => true))
        ->runQueued(Queued::make()->completionMessage(fn (): string => 'done')))
        ->toThrow(RuntimeException::class, 'cannot serialise a closure retryWhen');
});

// ── Setter validation ────────────────────────────────────────────

it('rejects a class-string that is not a CompletionMessage', function (string $options) {
    expect(fn () => $options::make()->completionMessage(ValueRowHandler::class))->toThrow(
        InvalidArgumentException::class,
        'AiGenerator: '.class_basename($options).'::completionMessage() expects a Closure or a class implementing '.CompletionMessage::class.'; got '.ValueRowHandler::class.'.',
    );
})->with([
    'inline' => [Inline::class],
    'queued' => [Queued::class],
]);
