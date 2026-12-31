<?php

use Statikbe\FilamentSolaris\Support\PlainValues;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategoryStatus;

it('accepts plain values, nested too', function () {
    PlainValues::assert([
        'string' => 'a',
        'int' => 1,
        'float' => 1.5,
        'bool' => false,
        'null' => null,
        'empty' => [],
        'nested' => ['list' => ['b', 2, 2.5, true, null, ['deep' => 'c']]],
    ], 'Subject');
})->throwsNoExceptions();

it('refuses anything else, naming its key path and type', function (Closure $values, string $message) {
    expect(fn () => PlainValues::assert($values(), 'AiGenerator: ->runData()'))
        ->toThrow(fn (InvalidArgumentException $e) => expect($e->getMessage())->toBe($message));
})->with([
    'closure' => [fn () => ['list' => fn () => 1], 'AiGenerator: ->runData() takes plain values only; list is a Closure.'],
    'object' => [fn () => ['when' => new DateTimeImmutable], 'AiGenerator: ->runData() takes plain values only; when is a DateTimeImmutable.'],
    'enum' => [fn () => ['status' => SeedCategoryStatus::cases()[0]], 'AiGenerator: ->runData() takes plain values only; status is a '.SeedCategoryStatus::class.'.'],
    'model' => [fn () => ['list' => new SeedCategory], 'AiGenerator: ->runData() takes plain values only; list is a '.SeedCategory::class.'. Pass its key.'],
    'nested' => [fn () => ['a' => 1, 'list' => [new stdClass]], 'AiGenerator: ->runData() takes plain values only; list.0 is a stdClass.'],
]);

it('accepts other types only when asked to, nested too', function () {
    $values = ['status' => SeedCategoryStatus::Draft, 'options' => ['when' => new DateTimeImmutable]];

    PlainValues::assert($values, 'Subject', [BackedEnum::class, DateTimeInterface::class]);

    expect(fn () => PlainValues::assert($values, 'Subject', [BackedEnum::class]))
        ->toThrow(InvalidArgumentException::class, 'Subject takes plain values, enums and dates only; options.when is a DateTimeImmutable.');
});
