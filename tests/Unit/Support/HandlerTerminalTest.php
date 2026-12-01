<?php

use Illuminate\Support\Sleep;
use Laravel\Ai\Files\Base64Image;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\HandlerTerminal;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Tests\Fixtures\AgainRetryDecider;
use Statikbe\FilamentSolaris\Tests\Fixtures\HandlerNotRetryableException;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;

beforeEach(function () {
    RecordingRowHandler::reset();
    RecordingChunkHandler::reset();
});

it('calls a per-row closure with a RowResult', function () {
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::using(function (RowResult $row) use (&$received) {
            $received[] = $row;
        }),
        'run-1',
        'run-1',
        ['tone' => 'warm'],
        SanitizerExecutor::make(new StripTagsSanitizer),
    );

    $source = ['id' => 9];
    $result = $terminal->writeRow(7, $source, ['name' => '<b>Hi</b>']);

    expect($received)->toHaveCount(1)
        ->and($received[0])->toBe($result)
        ->and($result->output)->toBe(['name' => 'Hi'])
        ->and($result->source)->toBe($source)
        ->and($result->attachments)->toBe([])
        ->and($result->index)->toBe(7)
        ->and($result->key)->toBe('run-1:7')
        ->and($result->runId)->toBe('run-1')
        ->and($result->userInput)->toBe(['tone' => 'warm']);
});

it('defers a per-chunk handler to commitChunk', function () {
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::bulk(function (array $rows) use (&$received) {
            $received[] = $rows;
        }),
        'uuid',
        null,
        [],
    );

    $row = $terminal->writeRow(0, null, ['a' => 1]);
    expect($received)->toBe([]);

    $terminal->commitChunk([$row]);
    expect($received)->toHaveCount(1)
        ->and($received[0])->toBe([$row])
        ->and($row->runId)->toBeNull()
        ->and($row->key)->toBe('uuid:0');
});

it('does not call a per-row handler again on commitChunk', function () {
    $called = 0;
    $terminal = new HandlerTerminal(Handle::using(function () use (&$called) {
        $called++;
    }), 'k', null, []);

    $terminal->commitChunk([$terminal->writeRow(0, null, [])]);

    expect($called)->toBe(1);
});

it('resolves a class handler once per terminal', function () {
    $resolved = 0;
    app()->bind(RecordingRowHandler::class, function () use (&$resolved) {
        $resolved++;

        return new RecordingRowHandler;
    });

    $terminal = new HandlerTerminal(Handle::using(RecordingRowHandler::class), 'k', null, []);
    $terminal->writeRow(0, null, ['a' => 1]);
    $terminal->writeRow(1, null, ['a' => 2]);

    expect($resolved)->toBe(1)
        ->and(RecordingRowHandler::$received)->toHaveCount(2);
});

it('resolves a class chunk handler and passes the chunk', function () {
    $terminal = new HandlerTerminal(Handle::bulk(RecordingChunkHandler::class), 'k', null, []);
    $terminal->commitChunk([$terminal->writeRow(0, null, ['a' => 1])]);

    expect(RecordingChunkHandler::$received)->toHaveCount(1);
});

it('reports handler error as its failure prefix and run-wide identifiers', function () {
    $terminal = new HandlerTerminal(Handle::using(fn () => null), 'k', null, []);

    expect($terminal->failurePrefix())->toBe('handler error: ')
        ->and($terminal->usesRunWideIdentifiers())->toBeTrue();
    $terminal->afterRow(null);
    $terminal->afterChunk([]);
});

it('puts the row files in RowResult attachments', function () {
    $image = new Base64Image(base64_encode('png-bytes'), 'image/png');
    $terminal = new HandlerTerminal(Handle::using(fn () => null), 'k', null, []);

    $row = $terminal->writeRow(3, ['id' => 1], ['a' => 1], [$image]);

    expect($row->attachments)->toBe([$image]);
});

// ── Retries (spec 55) ────────────────────────────────────────────

/**
 * A closure that throws $e for the first $failures calls and records every payload it receives.
 *
 * @param  array<int, mixed>  $received
 */
function flakyHandler(int $failures, Throwable $e, array &$received): Closure
{
    return function (mixed $payload) use ($failures, $e, &$received): void {
        $received[] = $payload;

        if (count($received) <= $failures) {
            throw $e;
        }
    };
}

it('retries a per-row handler with the same RowResult', function () {
    Sleep::fake();
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::using(flakyHandler(1, new RuntimeException('again'), $received))->tries(2),
        'run-1',
        'run-1',
        [],
    );

    $row = $terminal->writeRow(4, null, ['a' => 1]);

    expect($received)->toHaveCount(2)
        ->and($received[0])->toBe($row)
        ->and($received[1])->toBe($row)
        ->and($row->key)->toBe('run-1:4');
    Sleep::assertSequence([Sleep::for(5)->seconds()]);
});

it('retries a bulk handler with the whole chunk', function () {
    Sleep::fake();
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::bulk(flakyHandler(2, new RuntimeException('again'), $received))->tries(3)->backoff([1, 2]),
        'k',
        null,
        [],
    );

    $rows = [$terminal->writeRow(0, null, ['a' => 1]), $terminal->writeRow(1, null, ['a' => 2])];
    expect($received)->toBe([]);

    $terminal->commitChunk($rows);

    expect($received)->toBe([$rows, $rows, $rows]);
    Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds()]);
});

it('does not retry a NotRetryable handler exception', function () {
    Sleep::fake();
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::using(flakyHandler(5, new HandlerNotRetryableException('nope'), $received))->tries(3),
        'k',
        null,
        [],
    );

    expect(fn () => $terminal->writeRow(0, null, []))->toThrow(HandlerNotRetryableException::class, 'nope')
        ->and($received)->toHaveCount(1);
    Sleep::assertNeverSlept();
});

it('rethrows the last error once the tries are used up, each wait capped at max_wait', function () {
    Sleep::fake();
    config()->set('filament-solaris.batch_tracking.retries.max_wait', 30);
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::using(flakyHandler(5, new RuntimeException('again'), $received))->tries(3)->backoff(100),
        'k',
        null,
        [],
    );

    expect(fn () => $terminal->writeRow(0, null, []))->toThrow(RuntimeException::class, 'again')
        ->and($received)->toHaveCount(3);
    Sleep::assertSequence([Sleep::for(30)->seconds(), Sleep::for(30)->seconds()]);
});

it('lets a retryWhen closure decide', function () {
    Sleep::fake();
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::using(flakyHandler(5, new RuntimeException('stop'), $received))
            ->tries(3)
            ->retryWhen(fn (Throwable $e): bool => $e->getMessage() === 'again'),
        'k',
        null,
        [],
    );

    expect(fn () => $terminal->writeRow(0, null, []))->toThrow(RuntimeException::class, 'stop')
        ->and($received)->toHaveCount(1);
});

it('lets a RetryDecider class decide', function () {
    Sleep::fake();
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::using(flakyHandler(1, new RuntimeException('again'), $received))
            ->tries(2)
            ->retryWhen(AgainRetryDecider::class),
        'k',
        null,
        [],
    );

    $terminal->writeRow(0, null, []);

    expect($received)->toHaveCount(2);
});

it('calls the handler once by default', function () {
    Sleep::fake();
    $received = [];
    $terminal = new HandlerTerminal(
        Handle::using(flakyHandler(1, new RuntimeException('again'), $received)),
        'k',
        null,
        [],
    );

    expect(fn () => $terminal->writeRow(0, null, []))->toThrow(RuntimeException::class, 'again')
        ->and($received)->toHaveCount(1);
    Sleep::assertNeverSlept();
});
