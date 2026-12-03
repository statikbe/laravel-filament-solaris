<?php

namespace Statikbe\FilamentSolaris\Testing\Concerns;

use Closure;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Statikbe\FilamentSolaris\Testing\FakeRecording;

/**
 * The transcription side of the dictation fakes: the action's transcription
 * is answered through laravel/ai's transcription fake with a canned transcript,
 * so the real upload reading, events, notifications and write-back run.
 *
 * While the fake is active, a dictation modal mounted without a recording gets
 * a small fake one (see {@see FakeRecording}), so a test can call the action
 * without uploading audio first.
 */
trait RepliesWithTranscript
{
    protected string $transcript = '';

    protected function useTranscript(string $transcript): void
    {
        $this->transcript = $transcript;

        FakeRecording::supply();
    }

    /**
     * Answer the action's transcription with the canned transcript.
     */
    public function replyToTranscription(TranscriptionPrompt $prompt): mixed
    {
        $this->recordCall(AiCallContext::descriptor()->name ?? static::callerLabel(), $this->transcript, $prompt);

        return $this->transcript;
    }

    /**
     * Get the predetermined transcript.
     */
    public function getTranscript(): string
    {
        return $this->transcript;
    }

    /**
     * Record a transcription of the dictation action.
     */
    public function recordCall(string $actionName, string $transcript, ?TranscriptionPrompt $prompt = null): void
    {
        $this->record([
            'name' => $actionName,
            'transcript' => $transcript,
            'prompt' => $prompt,
        ]);
    }

    /**
     * Assert that a non-empty transcript was processed by the last call.
     */
    public function assertTranscribed(): void
    {
        $this->assertCalled();

        $lastCall = end($this->calls);
        Assert::assertNotEmpty(
            $lastCall['transcript'],
            'Expected a transcription to be processed, but the transcript was empty.'
        );
    }

    /**
     * Assert the last call's transcript with a callback.
     */
    public function assertTranscribedWith(Closure $callback): void
    {
        $this->assertCalled();

        $lastCall = end($this->calls);
        $callback($lastCall['transcript']);
    }
}
