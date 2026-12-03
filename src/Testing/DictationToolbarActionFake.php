<?php

namespace Statikbe\FilamentSolaris\Testing;

use Statikbe\FilamentSolaris\Actions\DictationToolbarAction;
use Statikbe\FilamentSolaris\Testing\Concerns\RepliesWithTranscript;

/**
 * Fake for {@see DictationToolbarAction}. The toolbar action has no AI
 * pipeline (pure transcription → cursor insert), so unlike
 * {@see DictationFieldActionFake} it only answers the transcription, through
 * laravel/ai's transcription fake with the canned transcript.
 */
class DictationToolbarActionFake extends SolarisFake
{
    use RepliesWithTranscript;

    public static function activate(string $transcript = ''): static
    {
        $fake = parent::activate();
        $fake->useTranscript($transcript);

        return $fake;
    }

    public static function callerClass(): string
    {
        return DictationToolbarAction::class;
    }
}
