<?php

use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\HookError;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;

it('collects hook errors in memory without touching succeeded', function () {
    $sink = new InMemoryBatchSink;
    $sink->record(new BatchOutcome(2, [], [], [new HookError(0, 'row hook error: x', ['a' => 1])]));

    expect($sink->succeeded())->toBe(2)
        ->and($sink->failures())->toBe([])
        ->and($sink->hookErrors())->toHaveCount(1)
        ->and($sink->hookErrors()[0]->reason)->toBe('row hook error: x');
});
