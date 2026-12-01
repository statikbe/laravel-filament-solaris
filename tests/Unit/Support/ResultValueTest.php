<?php

use Illuminate\Support\Facades\Exceptions;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\ResultValue;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\UuidSubject;

it('keeps scalars and arrays as the value', function (mixed $returned) {
    $result = ResultValue::fromReturn(3, 'k', $returned);

    expect($result)->toBeInstanceOf(CollectedResult::class)
        ->and($result->index)->toBe(3)
        ->and($result->key)->toBe('k')
        ->and($result->value)->toBe($returned)
        ->and($result->subject)->toBeNull();
})->with([
    'string' => ['hello'],
    'int' => [42],
    'bool' => [true],
    'null' => [null],
    'list' => [[1, 2, 3]],
    'map' => [['score' => 7, 'tags' => ['a', 'b']]],
]);

it('turns a returned model into the subject with an empty value', function () {
    $model = (new SeedCategory)->forceFill(['id' => 5, 'name' => 'secret']);
    $result = ResultValue::fromReturn(0, null, $model);

    expect($result->subject)->toBe($model)
        ->and($result->value)->toBeNull()
        ->and($result->key)->toBeNull();
});

it('builds a subject-only result from a model', function () {
    $model = (new UuidSubject)->forceFill(['id' => '9b2f1c3e-0000-4000-8000-000000000001']);
    $result = ResultValue::fromModel(2, 'x', $model);

    expect($result->index)->toBe(2)
        ->and($result->key)->toBe('x')
        ->and($result->subject)->toBe($model)
        ->and($result->value)->toBeNull();
});

it('reduces nested models to morph references, never attribute dumps', function () {
    $int = (new SeedCategory)->forceFill(['id' => 5, 'name' => 'secret']);
    $uuid = (new UuidSubject)->forceFill(['id' => '9b2f1c3e-0000-4000-8000-000000000001', 'name' => 'secret']);

    $result = ResultValue::fromReturn(0, null, ['main' => $int, 'others' => [$uuid], 'list' => collect([$int])]);

    expect($result->subject)->toBeNull()
        ->and($result->value)->toBe([
            'main' => ['type' => $int->getMorphClass(), 'id' => '5'],
            'others' => [['type' => $uuid->getMorphClass(), 'id' => '9b2f1c3e-0000-4000-8000-000000000001']],
            'list' => [['type' => $int->getMorphClass(), 'id' => '5']],
        ]);
});

it('stores null and reports when the value cannot be encoded', function (Closure $make, string $reported) {
    Exceptions::fake();

    $result = ResultValue::fromReturn(1, 'k', $make());

    expect($result->value)->toBeNull()
        ->and($result->index)->toBe(1)
        ->and($result->key)->toBe('k')
        ->and($result->subject)->toBeNull();
    Exceptions::assertReported($reported);
})->with([
    'closure' => [fn () => fn () => 'x', InvalidArgumentException::class],
    'nested closure' => [fn () => ['a' => fn () => 'x'], InvalidArgumentException::class],
    'resource' => [fn () => fopen('php://memory', 'r'), JsonException::class],
    'invalid utf8' => [fn () => "\xB1\x31", JsonException::class],
]);
