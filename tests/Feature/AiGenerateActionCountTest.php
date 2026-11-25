<?php

use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(fn () => AiGenerateActionFake::reset());
afterEach(fn () => AiGenerateActionFake::reset());

it('throws its own message when ->count() resolves below 1', function (int|Closure $count) {
    AiGenerateAction::fakeEach([['records' => [], 'failed' => []]]);

    $action = AiGenerateAction::make('zeroCount')
        ->forModel(SeedCategory::class)
        ->prompt('Seed.')
        ->count($count)
        ->createRecords();

    expect(fn () => $action->execute())
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->count() must resolve to a positive integer; got ');
})->with([
    'zero' => [0],
    'closure resolving negative' => [fn () => fn (array $userInput): int => -1],
]);
