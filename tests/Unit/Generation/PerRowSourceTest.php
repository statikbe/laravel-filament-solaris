<?php

use Statikbe\FilamentSolaris\Generation\PerRowSource;
use Statikbe\FilamentSolaris\Generation\Rows;

it('carries source, context and userInput into PerRowSource', function () {
    $per = Rows::from([['a' => 1]])->context(['a'])->userInput(['tone' => 'warm'])->onePerCall();

    expect($per)->toBeInstanceOf(PerRowSource::class)
        ->and($per->getSource())->toBe([['a' => 1]])
        ->and($per->getContext())->toBe(['a'])
        ->and($per->getUserInput())->toBe(['tone' => 'warm'])
        ->and($per->getAttachmentsResolver())->toBeNull();
});

it('rejects onePerCall after an explicit perCall', function () {
    Rows::from([])->perCall(5)->onePerCall();
})->throws(InvalidArgumentException::class, 'AiGenerator: ->onePerCall() and ->perCall() are mutually exclusive.');

it('has no perCall on PerRowSource', function () {
    expect(method_exists(PerRowSource::class, 'perCall'))->toBeFalse();
});

it('stores the per-row attachments closure', function () {
    $closure = fn ($row) => [];
    $per = Rows::from([])->onePerCall()->attachments($closure);

    expect($per->getAttachmentsResolver())->toBe($closure);
});
