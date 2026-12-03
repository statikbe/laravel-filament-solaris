<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use PHPUnit\Framework\ExpectationFailedException;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Tests\Fixtures\AiFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\DictationFormComponent;

// Spec 58: every text fake's assertPrompted() is reachable statically on the
// class it fakes, like the other assertions.

it('asserts an AiFormAction prompt statically', function () {
    AiFormAction::fake(['summary' => 'Form summary.']);

    Livewire::test(AiFormComponent::class)
        ->fillForm(['title' => 'Title', 'body' => 'Body of the article.'])
        ->callAction('generateSummary');

    AiFormAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Body of the article.'));
    expect(fn () => AiFormAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Not in the prompt.')))
        ->toThrow(ExpectationFailedException::class, 'An expected AiFormAction prompt was not received.');
});

it('asserts an AiGenerateAction prompt statically', function () {
    AiGenerateAction::fake(['summary' => 'Generated summary.']);

    AiGenerateAction::make('summarise')
        ->prompt('Summarise the catalogue.')
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])
        ->handleUsing(fn (array $data) => null)
        ->execute();

    AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Summarise the catalogue.'));
    expect(fn () => AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Not in the prompt.')))
        ->toThrow(ExpectationFailedException::class, 'An expected AiGenerateAction prompt was not received.');
});

it('asserts the dictation action\'s AI prompt on the transcript statically', function () {
    DictationFieldAction::fake('Spoken words.', ['summary' => 'Cleaned up.']);

    Livewire::test(DictationFormComponent::class)
        ->callFormComponentAction('summary', 'dictateAndSummarize')
        ->assertFormSet(['summary' => 'Cleaned up.']);

    DictationFieldAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Spoken words.'));
    expect(fn () => DictationFieldAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Not in the prompt.')))
        ->toThrow(ExpectationFailedException::class, 'An expected DictationFieldAction prompt was not received.');
});

it('fails a static assertPrompted() without a fake', function () {
    expect(fn () => AiFormAction::assertPrompted(fn (AgentPrompt $prompt): bool => true))
        ->toThrow(ExpectationFailedException::class);
});
