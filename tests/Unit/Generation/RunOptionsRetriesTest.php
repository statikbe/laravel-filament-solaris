<?php

use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;

it('defaults AI-call retries to off', function (Inline|Queued $options) {
    expect($options->getRetries())->toBe(0)
        ->and($options->getBackoff())->toBe([5, 30, 120]);
})->with([
    'inline' => fn () => Inline::make(),
    'queued' => fn () => Queued::make(),
]);

it('sets AI-call retries and backoff', function (Inline|Queued $options) {
    $options->retries(3, backoff: 10);

    expect($options->getRetries())->toBe(3)
        ->and($options->getBackoff())->toBe(10)
        ->and($options->retries(1, [1, 2])->getBackoff())->toBe([1, 2]);
})->with([
    'inline' => fn () => Inline::make(),
    'queued' => fn () => Queued::make(),
]);

it('rejects negative retries and backoff values', function (Inline|Queued $options) {
    expect(fn () => $options->retries(-1))->toThrow(InvalidArgumentException::class, 'AiGenerator: ->retries() needs zero or more retries.')
        ->and(fn () => $options->retries(1, -5))->toThrow(InvalidArgumentException::class, 'AiGenerator: ->retries() backoff values must be zero or more seconds.')
        ->and(fn () => $options->retries(1, [5, -1]))->toThrow(InvalidArgumentException::class, 'AiGenerator: ->retries() backoff values must be zero or more seconds.')
        ->and(fn () => $options->retries(1, []))->toThrow(InvalidArgumentException::class, 'AiGenerator: ->retries() backoff needs at least one value.');
})->with([
    'inline' => fn () => Inline::make(),
    'queued' => fn () => Queued::make(),
]);
