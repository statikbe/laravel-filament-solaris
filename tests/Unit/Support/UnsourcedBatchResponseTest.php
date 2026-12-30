<?php

use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;

function unsourcedAnswer(array $structured, FinishReason $reason = FinishReason::Stop): StructuredAgentResponse
{
    // Without its constructor, whose arguments differ between laravel/ai versions.
    $step = (new ReflectionClass(Step::class))->newInstanceWithoutConstructor();
    $step->finishReason = $reason;

    return (new StructuredAgentResponse('id', $structured, '', new TextUsage, new Meta))->withSteps(collect([$step]));
}

it('takes an explicit empty list as nothing found', function () {
    expect(BatchResponse::fromUnsourcedCall(unsourcedAnswer(['records' => []]))->isEmpty())->toBeTrue();
});

it('accepts an answer with only failures', function () {
    $response = BatchResponse::fromUnsourcedCall(unsourcedAnswer(['failed' => [['identifier' => 'photo', 'reason' => 'blurry']]]));

    expect($response->isEmpty())->toBeFalse()->and($response->failed)->toHaveCount(1);
});

it('refuses an answer without records', function (array $answer) {
    BatchResponse::fromUnsourcedCall(unsourcedAnswer($answer));
})->with([[[]], [['failed' => []]], [['records' => null]]])
    ->throws(BatchGenerationException::class, 'AI response error: the answer has no records');

it('refuses an answer cut off at the token limit, whatever it holds', function (array $answer) {
    BatchResponse::fromUnsourcedCall(unsourcedAnswer($answer, FinishReason::Length));
})->with([[[]], [['records' => [['name' => 'a']]]]])
    ->throws(BatchGenerationException::class, 'AI response error: the answer was cut off at the token limit');
