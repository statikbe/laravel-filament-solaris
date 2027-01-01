<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\ConversationalFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\CustomGeneratorAiFormAction;
use Statikbe\FilamentSolaris\Tests\Fixtures\CustomGeneratorFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\PreviewFormComponent;

beforeEach(function () {
    AiFormActionFake::reset();
});

afterEach(function () {
    AiFormActionFake::reset();
});

it('answers a refinement turn with the fakeRefinement response through the real agent call', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);

    $fake = AiFormAction::fake(['summary' => 'Initial.'])
        ->fakeRefinement(['_message' => 'Shortened it.', 'summary' => 'Refined.']);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'Test', 'body' => 'Content'])
        ->callAction('generateSummary')
        ->call('solarisRefinePreview', 'Make it shorter');

    expect($component->get('solarisPreviewData.values.summary'))->toBe('Refined.')
        ->and($component->get('solarisPreviewData.messages.2.content'))->toBe('Shortened it.');

    // Both the first call and the refinement turn fire the real event.
    Event::assertDispatchedTimes(SolarisResponseReceived::class, 2);
    Event::assertDispatched(SolarisResponseReceived::class, fn (SolarisResponseReceived $e): bool => $e->actionName === 'generateSummary');
    Event::assertNotDispatched(SolarisResponseFailed::class);

    // The refinement is recorded as a refinement, not as a pipeline call.
    $fake->assertCalledTimes(1);
    $fake->assertRefinedTimes(1);
    $fake->assertRefinedWith(fn (string $message) => expect($message)->toBe('Make it shorter'));
    $fake->assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Make it shorter');
});

it('answers further refinement turns with the action response once the queue is empty', function () {
    $fake = AiFormAction::fake(['summary' => 'Default.'])
        ->fakeRefinement(['summary' => 'First refine.']);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'Test', 'body' => 'Content'])
        ->callAction('generateSummary')
        ->call('solarisRefinePreview', 'One')
        ->call('solarisRefinePreview', 'Two');

    expect($component->get('solarisPreviewData.values.summary'))->toBe('Default.');
    $fake->assertRefinedTimes(2);
});

function ensureConversationTables(): void
{
    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }
}

function signInConversationUser(): void
{
    $user = new User;
    $user->id = 1;
    test()->actingAs($user);
}

function conversationMessageCount(string $conversationId): int
{
    return DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count();
}

it('continues the stored conversation when a user is signed in', function () {
    ensureConversationTables();
    signInConversationUser();

    AiFormAction::fake(['summary' => 'Initial.'])
        ->fakeRefinement(['summary' => 'Refined.']);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'Test', 'body' => 'Content'])
        ->callAction('generateSummary');

    $conversationId = $component->get('solarisPreviewData.conversationId');

    expect($conversationId)->toBeString()
        ->and(conversationMessageCount($conversationId))->toBe(2);

    $component->call('solarisRefinePreview', 'Make it shorter');

    // The refinement turn (user + assistant) is stored in the same conversation.
    expect($component->get('solarisPreviewData.values.summary'))->toBe('Refined.')
        ->and($component->get('solarisPreviewData.conversationId'))->toBe($conversationId)
        ->and(conversationMessageCount($conversationId))->toBe(4)
        ->and(DB::table('agent_conversations')->count())->toBe(1);
});

it('keeps the conversation a refinement started when the first call had no user', function () {
    ensureConversationTables();

    AiFormAction::fake(['summary' => 'Initial.'])
        ->fakeRefinement(['summary' => 'First.'])
        ->fakeRefinement(['summary' => 'Second.']);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'Test', 'body' => 'Content'])
        ->callAction('generateSummary');

    expect($component->get('solarisPreviewData.conversationId'))->toBeNull();

    signInConversationUser();

    $component->call('solarisRefinePreview', 'One');

    $conversationId = $component->get('solarisPreviewData.conversationId');

    expect($conversationId)->toBeString()
        ->and(conversationMessageCount($conversationId))->toBe(2);

    $component->call('solarisRefinePreview', 'Two');

    expect($component->get('solarisPreviewData.values.summary'))->toBe('Second.')
        ->and($component->get('solarisPreviewData.conversationId'))->toBe($conversationId)
        ->and(conversationMessageCount($conversationId))->toBe(4)
        ->and(DB::table('agent_conversations')->count())->toBe(1);
});

it('leaves the conversation alone when its user is no longer signed in', function (bool $someoneElse) {
    ensureConversationTables();
    signInConversationUser();
    AiFormAction::fake(['summary' => 'Initial.'])->fakeRefinement(['summary' => 'Refined.']);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'Test', 'body' => 'Content'])
        ->callAction('generateSummary');
    $conversationId = $component->get('solarisPreviewData.conversationId');

    $someoneElse ? test()->actingAs((new User)->forceFill(['id' => 2])) : auth()->forgetUser();
    $component->call('solarisRefinePreview', 'Make it shorter');

    expect($component->get('solarisPreviewData.values.summary'))->toBe('Refined.')
        ->and(conversationMessageCount($conversationId))->toBe(2)
        ->and($component->get('solarisPreviewData.conversationId'))->not->toBe($conversationId);
})->with(['signed out' => false, 'someone else' => true]);

it('shows the real error notification under fakeError', function () {
    AiFormAction::fakeError('Nope');

    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateDirect')
        ->assertNotified(filament_solaris_trans('notifications.error'))
        ->assertFormSet(['summary' => '']);
});

it('warns about empty source fields under the fake, as without it', function () {
    $fake = AiFormAction::fake(['summary' => 'S']);

    Livewire::test(PreviewFormComponent::class)
        ->callAction('generateDirect')
        ->assertNotified()
        ->assertFormSet(['summary' => '']);

    $fake->assertNotCalled();
});

it('uses a subclass\'s buildPipelineGenerator() for a refinement turn too', function () {
    CustomGeneratorAiFormAction::$builds = 0;
    AiFormAction::fake(['summary' => 'Initial.'])->fakeRefinement(['summary' => 'Refined.']);

    $component = Livewire::test(CustomGeneratorFormComponent::class)
        ->fillForm(['title' => 'Test', 'body' => 'Content'])
        ->callAction('refineCustom')
        ->call('solarisRefinePreview', 'Make it shorter');

    expect($component->get('solarisPreviewData.values.summary'))->toBe('Refined.')
        ->and(CustomGeneratorAiFormAction::$builds)->toBe(2);
});
