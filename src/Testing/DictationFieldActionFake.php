<?php

namespace Statikbe\FilamentSolaris\Testing;

use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Prompts\AgentPrompt;
use LogicException;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Testing\Concerns\RepliesWithTranscript;

/**
 * Fake for {@see DictationFieldAction} (and subclasses). The transcription is
 * answered through laravel/ai's transcription fake with the canned transcript.
 * When the action feeds the transcript through a prompt, that AI call is
 * answered with the canned AI response by an {@see AiFormActionFake}, which is
 * also the active AiFormAction fake (so `AiFormAction::assertCalledWith()` sees
 * the call, as before).
 */
class DictationFieldActionFake extends SolarisFake
{
    use RepliesWithTranscript;

    protected ?AiFormActionFake $aiFake = null;

    protected ?string $misuse = null;

    /**
     * Activate the fake with a predetermined transcript and optional AI response.
     *
     * @param  array<string, mixed>|null  $aiResponse
     */
    public static function activate(string $transcript = '', ?array $aiResponse = null): static
    {
        $fake = parent::activate();
        $fake->useTranscript($transcript);

        if ($aiResponse !== null) {
            $fake->aiFake = AiFormActionFake::activate($aiResponse);
        }

        return $fake;
    }

    /**
     * Reset the fake, including the AiFormActionFake it activated (when that is
     * still the active one).
     */
    public static function reset(): void
    {
        $aiFake = static::isActive() ? static::getInstance()->aiFake : null;

        parent::reset();

        if ($aiFake !== null && FakeRouter::registered(AiFormAction::class) === $aiFake) {
            AiFormActionFake::reset();
        }
    }

    public static function callerClass(): string
    {
        return DictationFieldAction::class;
    }

    /**
     * Answer the action's AI call on the transcript with the canned AI response.
     */
    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        if ($this->aiFake === null) {
            $this->misuse = 'DictationFieldAction::fake() got no AI response, but the action sent the transcript through '
                .'a prompt. Pass one: DictationFieldAction::fake($transcript, $aiResponse).';

            throw new LogicException($this->misuse);
        }

        return $this->aiFake->reply($prompt, $attachments, $provider, $model);
    }

    public function recordPrompt(AgentPrompt $prompt): void
    {
        parent::recordPrompt($prompt);

        $this->aiFake?->recordPrompt($prompt);
    }

    public function misuse(): ?string
    {
        return $this->misuse;
    }
}
