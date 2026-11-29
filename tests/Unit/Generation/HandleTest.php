<?php

use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;

it('builds a per-row handle from a closure', function () {
    $closure = fn (RowResult $row) => null;
    $handle = Handle::using($closure);

    expect($handle->getHandler())->toBe($closure)
        ->and($handle->isPerChunk())->toBeFalse();
});

it('builds a per-chunk handle from a class', function () {
    $handle = Handle::bulk(RecordingChunkHandler::class);

    expect($handle->getHandler())->toBe(RecordingChunkHandler::class)
        ->and($handle->isPerChunk())->toBeTrue();
});

it('builds a per-row handle from a class', function () {
    expect(Handle::using(RecordingRowHandler::class)->isPerChunk())->toBeFalse();
});

it('rejects an unknown handler class', function () {
    Handle::using('App\\Missing\\Handler');
})->throws(InvalidArgumentException::class, 'Handle::using() expects a Closure or a class implementing');

it('rejects a class that does not implement RowHandler', function () {
    Handle::using(stdClass::class);
})->throws(InvalidArgumentException::class, 'Handle::using()');

it('rejects a RowHandler class for Handle::bulk()', function () {
    Handle::bulk(RecordingRowHandler::class);
})->throws(InvalidArgumentException::class, 'Handle::bulk() expects a Closure or a class implementing');

it('round-trips a RowResult through serialize', function () {
    $row = new RowResult(['a' => 1], ['id' => 5], [], 3, 'run:3', 'run', ['x' => 'y']);

    expect(unserialize(serialize($row)))->toEqual($row);
});
