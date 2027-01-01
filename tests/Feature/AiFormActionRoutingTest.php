<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Testing\DictationFieldActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\ConversationalFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\CustomGeneratorAiFormAction;
use Statikbe\FilamentSolaris\Tests\Fixtures\CustomGeneratorFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\DictationFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\LookupTool;
use Statikbe\FilamentSolaris\Tests\Fixtures\PreviewFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ProviderFormComponent;

beforeEach(function () {
    AiFormActionFake::reset();
    DictationFieldActionFake::reset();
    PreviewFormComponent::$written = [];
});

afterEach(function () {
    AiFormActionFake::reset();
    DictationFieldActionFake::reset();
});

function routingCallDirect(): void
{
    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateDirect');
}

/**
 * Capture prompt-logger lines as [message, context] pairs, in order.
 *
 * @return ArrayObject<int, array{string, array<string, mixed>}>
 */
function routingCapturePromptLog(): ArrayObject
{
    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);

    $lines = new ArrayObject;
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->withArgs(function (string $message, array $context) use ($lines) {
        $lines[] = [$message, $context];

        return true;
    });

    return $lines;
}

it('fills the form through the real routed path', function () {
    SolarisAgent::fake([['summary' => 'Real S']]);

    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateDirect')
        ->assertFormSet(['summary' => 'Real S']);

    SolarisAgent::assertPrompted(fn ($prompt) => $prompt->contains('Summarize.'));
});

it('fires SolarisResponseReceived exactly once on the real path', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    SolarisAgent::fake([['summary' => 'Real S']]);

    routingCallDirect();

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertNotDispatched(SolarisResponseFailed::class);
});

it('fires SolarisResponseReceived exactly once under the fake', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    AiFormAction::fake(['summary' => 'Fake S']);

    routingCallDirect();

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertNotDispatched(SolarisResponseFailed::class);
});

it('fires SolarisResponseFailed exactly once under fakeError and shows the real error notification', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    AiFormAction::fakeError('Nope');

    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateDirect')
        ->assertNotified(filament_solaris_trans('notifications.error'))
        ->assertFormSet(['summary' => '']);

    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $e): bool => $e->exception->getMessage() === 'Nope');
    Event::assertNotDispatched(SolarisResponseReceived::class);
});

it('fails the call with the timeout text under fakeTimeout, through the real error notification', function () {
    Event::fake([SolarisResponseFailed::class]);
    AiFormAction::fakeTimeout();

    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateDirect')
        ->assertNotified(filament_solaris_trans('notifications.timeout'));

    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $e): bool => $e->exception->getMessage() === filament_solaris_trans('notifications.timeout'));
});

it('notifies once and fires one failure event when the real provider throws', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    SolarisAgent::fake([fn () => throw new RuntimeException('Provider exploded')]);

    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateDirect')
        ->assertNotified(filament_solaris_trans('notifications.error'))
        ->assertFormSet(['summary' => '']);

    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertNotDispatched(SolarisResponseReceived::class);
});

it('does not write _message on a conversational real run', function () {
    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    $user = new User;
    $user->id = 1;
    $this->actingAs($user);

    ConversationalSolarisAgent::fake([['_message' => 'hi', 'summary' => 'S']]);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateSummary');

    $preview = $component->get('solarisPreviewData');

    expect($preview['values'])->toBe(['summary' => 'S'])
        ->and($preview['failedLabels'])->toBe([])
        ->and($preview['conversationId'])->toBeString()->not->toBe('fake-conversation-id')
        ->and($preview['messages'][0]['content'])->toBe('hi');

    ConversationalSolarisAgent::assertPrompted(fn ($prompt) => $prompt->contains('Summarize the content'));
});

it('unwraps field metadata on the real path', function () {
    SolarisAgent::fake([[
        'summary' => ['value' => 'S', 'evidence' => 'derived'],
        'category' => ['value' => 'tech', 'evidence' => 'verbatim'],
    ]]);

    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateWithMetadata')
        ->assertFormSet(['summary' => 'S', 'category' => 'tech']);

    expect(PreviewFormComponent::$written)->toBe([[
        'values' => ['summary' => 'S', 'category' => 'tech'],
        'metadata' => ['summary' => ['evidence' => 'derived'], 'category' => ['evidence' => 'verbatim']],
    ]]);
});

it('uses the action provider and model, not the config default', function () {
    config()->set('filament-solaris.ai.default_provider', 'openai');
    config()->set('filament-solaris.ai.default_model', 'gpt-default');

    Event::fake([SolarisResponseReceived::class]);
    SolarisAgent::fake([['summary' => 'S']]);

    Livewire::test(ProviderFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateWithProvider')
        ->assertFormSet(['summary' => 'S']);

    Event::assertDispatched(SolarisResponseReceived::class, fn (SolarisResponseReceived $event): bool => $event->provider === 'anthropic'
        && $event->model === 'claude-sonnet-4-5-20250514'
        && $event->actionName === 'generateWithProvider'
        && $event->actionClass === AiFormAction::class);
});

it('records and writes a dictation prompt-builder run under the fake', function () {
    DictationFieldAction::fake(
        transcript: 'Spoken words.',
        aiResponse: ['summary' => 'Dictated summary.'],
    );

    Livewire::test(DictationFormComponent::class)
        ->callFormComponentAction('summary', 'dictateAndSummarize')
        ->assertFormSet(['summary' => 'Dictated summary.']);

    DictationFieldAction::assertProcessedWith(function (array $sourceData, string $prompt) {
        expect($sourceData)->toBe(['transcription' => 'Spoken words.'])
            ->and($prompt)->toContain('Summarize the transcription');
    });
});

it('logs the prompt once, through the generator, on the real path', function () {
    $lines = routingCapturePromptLog();
    SolarisAgent::fake([['summary' => 'Real S']]);

    routingCallDirect();

    $messages = array_map(fn (array $line): string => $line[0], $lines->getArrayCopy());

    expect(array_count_values($messages))->toMatchArray([
        'Filament Solaris — Prompt' => 1,
        'Filament Solaris — Agent Schema' => 1,
        'Filament Solaris — Response' => 1,
    ]);
});

it('logs the prompt, agent schema and response under the fake too', function () {
    $lines = routingCapturePromptLog();
    AiFormAction::fake(['summary' => 'Fake S']);

    routingCallDirect();

    $messages = array_map(fn (array $line): string => $line[0], $lines->getArrayCopy());

    expect($messages)->toContain('Filament Solaris — Prompt')
        ->and($messages)->toContain('Filament Solaris — Response')
        ->and($messages)->toContain('Filament Solaris — Agent Schema');
});

it('keeps the fake attached when a subclass overrides buildPipelineGenerator() without parent::', function () {
    CustomGeneratorAiFormAction::$builds = 0;
    AiFormAction::fake(['summary' => 'Fake S']);

    Livewire::test(CustomGeneratorFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateCustom')
        ->assertFormSet(['summary' => 'Fake S']);

    expect(CustomGeneratorAiFormAction::$builds)->toBe(1);
    AiFormAction::assertCalledTimes(1);
});

it('keeps the action tools on a real refinement turn', function () {
    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    $user = new User;
    $user->id = 1;
    $this->actingAs($user);

    ConversationalSolarisAgent::fake([
        ['_message' => 'hi', 'summary' => 'S'],
        ['_message' => 'shorter', 'summary' => 'Short'],
    ]);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateWithTools');

    $component->call('solarisRefinePreview', 'Make it shorter');

    expect($component->get('solarisPreviewData.values.summary'))->toBe('Short');

    // The tools laravel/ai hands the provider: the runtime override, else the agent's declared tools.
    $usesLookupTool = fn (AgentPrompt $prompt): bool => collect($prompt->tools ?? [...$prompt->agent->tools()])
        ->contains(fn ($tool) => $tool instanceof LookupTool);

    ConversationalSolarisAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->contains('Summarize the content') && $usesLookupTool($prompt));
    ConversationalSolarisAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->contains('Make it shorter') && $usesLookupTool($prompt));
});
