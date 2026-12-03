<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Ai\Files\Base64Audio;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Actions\DictationToolbarAction;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Testing\DictationFieldActionFake;
use Statikbe\FilamentSolaris\Testing\FakeRouter;
use Statikbe\FilamentSolaris\Testing\WithAiFormActionFake;
use Statikbe\FilamentSolaris\Testing\WithDictationFieldActionFake;
use Statikbe\FilamentSolaris\Testing\WithDictationToolbarActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AiFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\DictationFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\DictationToolbarFormComponent;

uses(WithDictationFieldActionFake::class, WithDictationToolbarActionFake::class, WithAiFormActionFake::class);

it('transcribes through laravel/ai on the real path under the fake and fires the real success event', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    DictationFieldAction::fake('Hello from the fake.');

    Livewire::test(DictationFormComponent::class)
        ->callFormComponentAction('body', 'dictateBody')
        ->assertFormSet(['body' => 'Hello from the fake.']);

    Event::assertDispatched(SolarisResponseReceived::class, fn (SolarisResponseReceived $event): bool => $event->actionName === 'dictateBody'
        && $event->actionClass === DictationFieldAction::class
        && $event->usage instanceof TranscriptionUsage);
    Event::assertNotDispatched(SolarisResponseFailed::class);

    $prompt = DictationFieldActionFake::getInstance()->calls()[0]['prompt'];
    expect($prompt)->toBeInstanceOf(TranscriptionPrompt::class)
        ->and($prompt->audio)->toBeInstanceOf(Base64Audio::class)
        ->and($prompt->language)->toBe(app()->getLocale());
});

it('transcribes the recording the test uploaded itself', function () {
    DictationFieldAction::fake('Uploaded words.');
    $audio = createTempUploadedFile('mine.webm', 'audio/webm', 'my-own-audio-bytes');

    Livewire::test(DictationFormComponent::class)
        ->mountFormComponentAction('body', 'dictateBody')
        ->set('mountedActions.0.data.'.DictationFieldAction::AUDIO_FIELD, [Str::uuid()->toString() => $audio])
        ->callMountedAction()
        ->assertFormSet(['body' => 'Uploaded words.']);

    $prompt = DictationFieldActionFake::getInstance()->calls()[0]['prompt'];
    expect($prompt->audio->content())->toBe('my-own-audio-bytes');
});

it('answers the AI cleanup call of the dictation action through its own fake', function () {
    DictationFieldAction::fake('Spoken words.', ['summary' => 'Cleaned up.']);

    Livewire::test(DictationFormComponent::class)
        ->callFormComponentAction('summary', 'dictateAndSummarize')
        ->assertFormSet(['summary' => 'Cleaned up.']);

    DictationFieldActionFake::getInstance()->assertPrompted(
        fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Spoken words.'),
    );
    DictationFieldAction::assertProcessedWith(fn (array $sourceData) => expect($sourceData)->toBe(['transcription' => 'Spoken words.']));
});

it('does not answer an un-faked AiFormAction with the dictation fake\'s AI response', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    DictationFieldAction::fake('Spoken words.', ['summary' => 'Dictated summary.']);

    Livewire::test(AiFormComponent::class)
        ->fillForm(['title' => 'Title', 'body' => 'Body'])
        ->callAction('generateSummary')
        ->assertNotified()
        ->assertFormSet(['summary' => null]);

    Event::assertNotDispatched(SolarisResponseReceived::class);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $event): bool => str_contains(
        $event->exception->getMessage(),
        'No Solaris fake for '.AiFormAction::class,
    ));
    DictationFieldAction::assertNotCalled();
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.AiFormAction::class);
});

it('keeps an AiFormAction fake and a dictation fake apart', function () {
    AiFormAction::fake(['summary' => 'Form summary.']);
    DictationFieldAction::fake('Spoken words.', ['summary' => 'Dictated summary.']);

    Livewire::test(DictationFormComponent::class)
        ->callFormComponentAction('summary', 'dictateAndSummarize')
        ->assertFormSet(['summary' => 'Dictated summary.']);

    Livewire::test(AiFormComponent::class)
        ->fillForm(['title' => 'Title', 'body' => 'Body'])
        ->callAction('generateSummary')
        ->assertFormSet(['summary' => 'Form summary.']);

    AiFormAction::assertCalledTimes(1);
    AiFormAction::assertCalledWith(fn (array $sourceData) => expect($sourceData)->toBe(['title' => 'Title', 'body' => 'Body']));
    DictationFieldAction::assertProcessedWith(fn (array $sourceData) => expect($sourceData)->toBe(['transcription' => 'Spoken words.']));
    AiFormActionFake::getInstance()->assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Body'));
    expect(fn () => AiFormActionFake::getInstance()->assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Spoken words.')))
        ->toThrow(ExpectationFailedException::class);
});

it('fails the test when a prompt-builder dictation is faked without an AI response', function () {
    DictationFieldAction::fake('Spoken words.');

    Livewire::test(DictationFormComponent::class)
        ->callFormComponentAction('summary', 'dictateAndSummarize')
        ->assertNotified();

    expect(fn () => DictationFieldActionFake::reset())
        ->toThrow(AssertionFailedError::class, 'DictationFieldAction::fake()');
});

it('fails an un-faked dictation while another Solaris fake is active, without a real call', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    AiFormAction::fake(['summary' => 'A summary']);
    $audio = createTempUploadedFile('recording.webm', 'audio/webm', 'audio-bytes');

    Livewire::test(DictationFormComponent::class)
        ->fillForm(['body' => 'Untouched.'])
        ->mountFormComponentAction('body', 'dictateBody')
        ->set('mountedActions.0.data.'.DictationFieldAction::AUDIO_FIELD, [Str::uuid()->toString() => $audio])
        ->callMountedAction()
        ->assertNotified()
        ->assertFormSet(['body' => 'Untouched.']);

    Event::assertNotDispatched(SolarisResponseReceived::class);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $event): bool => str_contains(
        $event->exception->getMessage(),
        'No Solaris fake for '.DictationFieldAction::class,
    ));
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.DictationFieldAction::class);
});

it('transcribes the toolbar dictation through laravel/ai on the real path under the fake', function () {
    Event::fake([SolarisResponseReceived::class]);
    DictationToolbarAction::fake('Toolbar words.');

    Livewire::test(DictationToolbarFormComponent::class)
        ->callFormComponentAction('body', 'solarisDictation', arguments: ['editorSelection' => null])
        ->assertNotified('Transcription inserted.');

    Event::assertDispatched(SolarisResponseReceived::class, fn (SolarisResponseReceived $event): bool => $event->actionClass === DictationToolbarAction::class
        && $event->usage instanceof TranscriptionUsage);
    DictationToolbarAction::assertTranscribedWith(fn (string $transcript) => expect($transcript)->toBe('Toolbar words.'));
});

it('fails an un-faked toolbar dictation while the field dictation is faked', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    DictationFieldAction::fake('Field words.');

    Livewire::test(DictationToolbarFormComponent::class)
        ->callFormComponentAction('body', 'solarisDictation', arguments: ['editorSelection' => null])
        ->assertNotDispatched('run-rich-editor-commands');

    Event::assertNotDispatched(SolarisResponseReceived::class);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $event): bool => str_contains(
        $event->exception->getMessage(),
        'No Solaris fake for '.DictationToolbarAction::class,
    ));
    DictationFieldAction::assertNotCalled();
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.DictationToolbarAction::class);
});
