<?php

use Laravel\Ai\Files\Base64Image;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\HandlerTerminal;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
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
