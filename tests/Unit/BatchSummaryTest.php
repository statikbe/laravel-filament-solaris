<?php

use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;

it('exposes completion counts, status and path flag', function () {
    $s = new BatchSummary(
        actionName: 'importCategories',
        runId: 'run-1',
        succeeded: 8,
        failed: 2,
        discarded: 1,
        status: BatchRunStatus::Completed,
        queued: true,
        userInput: ['focus' => 'seo'],
    );

    expect($s->actionName)->toBe('importCategories')
        ->and($s->runId)->toBe('run-1')
        ->and($s->succeeded)->toBe(8)
        ->and($s->failed)->toBe(2)
        ->and($s->discarded)->toBe(1)
        ->and($s->status)->toBe(BatchRunStatus::Completed)
        ->and($s->queued)->toBeTrue()
        ->and($s->userInput)->toBe(['focus' => 'seo'])
        ->and($s->total())->toBe(10);
});

it('defaults hookErrors to zero', function () {
    $s = new BatchSummary(
        actionName: 'demo',
        runId: null,
        succeeded: 1,
        failed: 0,
        discarded: 0,
        status: BatchRunStatus::Completed,
        queued: false,
    );

    expect($s->hookErrors)->toBe(0);
});

it('defaults the collected results to empty and not truncated', function () {
    $s = new BatchSummary(
        actionName: 'demo',
        runId: null,
        succeeded: 1,
        failed: 0,
        discarded: 0,
        status: BatchRunStatus::Completed,
        queued: false,
    );

    expect($s->results)->toBe([])
        ->and($s->resultsTruncated)->toBeFalse();
});

it('carries collected results and the truncated flag', function () {
    $result = new CollectedResult(0, 'k:0', ['ok' => true], null);

    $s = new BatchSummary(
        actionName: 'demo',
        runId: null,
        succeeded: 1,
        failed: 0,
        discarded: 0,
        status: BatchRunStatus::Completed,
        queued: false,
        results: [$result],
        resultsTruncated: true,
    );

    expect($s->results)->toBe([$result])
        ->and($s->resultsTruncated)->toBeTrue();
});
