<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures\Fakes;

use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Prompts\ImagePrompt;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Statikbe\FilamentSolaris\Testing\SolarisFake;
use Throwable;

/**
 * A fake that answers every prompt with one scripted reply and records each
 * call. Subclassed per caller, because a fake's caller is static.
 */
abstract class ScriptedFake extends SolarisFake
{
    public mixed $replyWith = ['summary' => 'scripted'];

    public mixed $imageReply = null;

    public mixed $transcriptionReply = null;

    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $this->record(['prompt' => $prompt]);

        if ($this->replyWith instanceof Throwable) {
            throw $this->replyWith;
        }

        return $this->replyWith;
    }

    public function replyToImage(ImagePrompt $prompt): mixed
    {
        $this->record(['image' => $prompt->prompt]);

        return $this->imageReply;
    }

    public function replyToTranscription(TranscriptionPrompt $prompt): mixed
    {
        $this->record(['transcription' => true]);

        return $this->transcriptionReply;
    }
}
