<?php

use Illuminate\Support\Facades\Exceptions;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\FailureReasons;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;

/* Spec 71: what a run remembers about why its rows failed. */

beforeEach(function () {
    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
});

afterEach(function () {
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function reasonsRun(array $meta = ['userInput' => ['a' => 1]]): SolarisBatchRun
{
    return SolarisBatchRun::create(['action_name' => 'import', 'status' => BatchRunStatus::Processing, 'meta' => $meta, 'started_at' => now()]);
}

function failFor(string $reason, FailureReason $kind, ?string $exception = null): FailedRecord
{
    return new FailedRecord(0, $reason, kind: $kind, exception: $exception);
}

/** The failures of two rows when the AI answers with `$response`, or the write of a row does `$write`. */
function failuresOf(Closure $response, ?Closure $write = null, bool $each = false): array
{
    $terminal = Mockery::mock(RowTerminal::class)->shouldIgnoreMissing();
    $terminal->shouldReceive('failurePrefix')->andReturn('write error: ');
    $terminal->shouldReceive('usesRunWideIdentifiers')->andReturn(false);
    $terminal->shouldReceive('writeRow')->andReturnUsing($write ?? fn () => true);

    $sink = new InMemoryBatchSink;
    $processor = new BatchProcessor('_index', $response, $terminal, $sink);
    $each
        ? $processor->processEach([['a' => 1]], fn (): array => [], $response)
        : $processor->process([['a' => 1]], 5);

    return array_map(fn (FailedRecord $f): array => [$f->kind, $f->exception], $sink->failures());
}

it('knows the reason of a failed call, batched and per row', function () {
    $wrapped = new BatchGenerationException('x', 0, RateLimitedException::forProvider('anthropic'));
    $expected = [[FailureReason::RateLimited, RateLimitedException::class]];

    expect(failuresOf(fn () => throw $wrapped))->toBe($expected)
        ->and(failuresOf(fn () => throw $wrapped, each: true))->toBe($expected);
});

it('knows the reason of a row that fails after the call', function (Closure $response, ?Closure $write, FailureReason $expected) {
    expect(failuresOf($response, $write))->toBe([[$expected, null]]);
})->with([
    'skipped by the AI' => [fn () => new BatchResponse([], []), null, FailureReason::Incomplete],
    'refused by the AI' => [fn () => BatchResponse::fromArray(['failed' => [['identifier' => 0, 'reason' => 'Unreadable']]]), null, FailureReason::Message],
    'refused without a reason' => [fn () => BatchResponse::fromArray(['failed' => [['identifier' => 0]]]), null, FailureReason::Other],
    'rejected by the app' => [fn () => new BatchResponse([['_index' => 0]], []), fn () => throw RowRejected::because('Exists'), FailureReason::Message],
    'a write error' => [fn () => new BatchResponse([['_index' => 0]], []), fn () => throw new RuntimeException('SQLSTATE'), FailureReason::Other],
]);

it('knows an answer it cannot use', function () {
    expect(failuresOf(fn () => BatchResponse::fromArray(['records' => 'x']))[0][0])->toBe(FailureReason::Incomplete)
        ->and(failuresOf(fn () => 'text', each: true)[0][0])->toBe(FailureReason::Incomplete)
        ->and(failuresOf(fn () => ['a', 'b'], each: true)[0][0])->toBe(FailureReason::Incomplete);
});

it('merges the reasons of several jobs into the run and keeps its other meta', function () {
    $run = reasonsRun();
    $sink = new DatabaseBatchSink($run->id);

    $sink->record(new BatchOutcome(0, [failFor('slow', FailureReason::Timeout, 'E')]));
    // Written by another process after this instance was loaded.
    SolarisBatchRun::query()->whereKey($run->id)->update(['meta->review_record' => 'record:x|1']);
    $sink->record(new BatchOutcome(0, [failFor('slow', FailureReason::Timeout, 'E'), failFor('Exists', FailureReason::Message)]));

    expect($run->fresh()->meta)->toBe([
        'userInput' => ['a' => 1],
        'failure_reasons' => [
            ['kind' => 'timeout', 'exception' => 'E', 'reason' => 'slow'],
            ['kind' => 'message', 'exception' => null, 'reason' => 'Exists'],
        ],
        'review_record' => 'record:x|1',
    ])->and($run->fresh()->failed)->toBe(3);
});

it('keeps a few reasons of each kind, however many there are', function () {
    $run = reasonsRun();
    FailureReasons::record($run->id, array_map(fn (int $i) => failFor(str_repeat('é', 900).$i, FailureReason::Message), range(1, 3)));
    FailureReasons::record($run->id, array_map(fn (int $i) => failFor("reason {$i}", FailureReason::Message), range(1, 300)));
    FailureReasons::record($run->id, [failFor('no credits', FailureReason::Unavailable)]);

    $reasons = FailureReasons::ofRun($run->fresh())->toArray();

    expect($reasons)->toHaveCount(6)
        ->and(mb_strlen($reasons[0]['reason']))->toBe(500)
        ->and($reasons[5]['kind'])->toBe('unavailable');
});

it('still records the failures when their reasons cannot be stored', function () {
    Exceptions::fake();
    $run = reasonsRun();
    SolarisBatchRun::saving(fn () => null);
    SolarisBatchRun::retrieved(fn () => throw new RuntimeException('no meta today'));

    (new DatabaseBatchSink($run->id))->record(new BatchOutcome(0, [failFor("bad \xB1 bytes", FailureReason::Other)]));
    SolarisBatchRun::flushEventListeners();

    expect($run->problems()->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'no meta today');
});

it('stores a reason with invalid characters', function () {
    $run = reasonsRun();
    FailureReasons::record($run->id, [failFor("bad \xB1 bytes", FailureReason::Other)]);

    expect(FailureReasons::ofRun($run->fresh())->toArray()[0]['reason'])->toBe('bad ? bytes');
});

it('says one reason, or that there are several', function (array $failures, string $text) {
    expect(FailureReasons::fromFailures($failures)->text())->toBe($text);
})->with([
    'nothing known (a 0.6 run)' => [[], 'Something went wrong. Please try again, or contact your administrator.'],
    'the same twice' => [fn () => [failFor('cURL 1', FailureReason::Timeout), failFor('cURL 2', FailureReason::Timeout)], 'The AI service took too long to answer. Please try again.'],
    'two without a text' => [fn () => [failFor('SQLSTATE', FailureReason::Other), failFor('x', FailureReason::Unknown, AiException::class)], 'Something went wrong. Please try again, or contact your administrator.'],
    'written for people' => [fn () => [failFor('Exists already.', FailureReason::Message)], 'Exists already.'],
    'several' => [fn () => [failFor('Exists.', FailureReason::Message), failFor('SQLSTATE', FailureReason::Other)], 'Rows failed for different reasons.'],
]);

it('gives a failed staged row its reason back', function () {
    $reasons = FailureReasons::fromFailures([failFor('slow', FailureReason::Timeout, 'E')]);
    $row = new SolarisStagedRecord(['reason' => 'slow', 'is_error' => true]);

    expect($reasons->failedRecord($row, 4, ['a' => 1]))->toEqual(new FailedRecord(4, 'slow', ['a' => 1], true, FailureReason::Timeout, 'E'))
        ->and($reasons->failedRecord(new SolarisStagedRecord(['reason' => 'other']), 4, null)->kind)->toBe(FailureReason::Other);
});

it('reports missing credits once', function () {
    Exceptions::fake();

    FailureReasons::fromFailures([
        failFor('no credits', FailureReason::Unavailable, InsufficientCreditsException::class),
        failFor('still none', FailureReason::Unavailable, InsufficientCreditsException::class),
    ])->announce('import', 'run-1');

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'FilamentSolaris: the AI provider refused the calls of action [import], run run-1: no credits');
});
