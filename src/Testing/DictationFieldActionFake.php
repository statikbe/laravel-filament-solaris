<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Prompts\AgentPrompt;
use LogicException;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Testing\Concerns\RepliesWithTranscript;

/**
 * Fake for {@see DictationFieldAction} (and subclasses). The transcription is
 * answered through laravel/ai's transcription fake with the canned transcript.
 * When the action feeds the transcript through a prompt, that AI call (made as
 * DictationFieldAction too) is answered with the canned AI response and
 * recorded here, for {@see assertProcessedWith()}. It never answers an
 * AiFormAction's calls, nor touches an AiFormAction fake.
 */
class DictationFieldActionFake extends SolarisFake
{
    use RepliesWithTranscript;

    /**
     * Shapes and records the replies to the action's AI calls on the
     * transcript; never registered, so it answers nothing else.
     */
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
            $fake->aiFake = AiFormActionFake::unregistered($aiResponse);
        }

        return $fake;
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

    /**
     * Assert the last AI call on the transcript, with the arguments of
     * {@see AiFormActionFake::assertCalledWith()}: source data (the
     * transcription), prompt, provider, model, timeout, options, attachments.
     */
    public function assertProcessedWith(Closure $callback): void
    {
        Assert::assertNotEmpty(
            $this->aiFake?->calls(),
            static::failureMessage('Expected DictationFieldAction to send the transcript through a prompt, but it did not.')
        );

        $this->aiFake->assertCalledWith($callback);
    }

    public function misuse(): ?string
    {
        return $this->misuse;
    }
}
