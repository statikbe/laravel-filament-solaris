<?php

namespace Statikbe\FilamentSolaris\Testing;

use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Testing\Concerns\RepliesWithCannedResponses;

/**
 * Fake for headless {@see AiGenerator} runs (inline and on the sync queue):
 * answers the AI calls a generator starts outside a Filament action. Calls from
 * an action are answered by that action's own fake.
 *
 * Each call is recorded with its prompt, attachments, provider and model; use
 * {@see assertPrompted()} to inspect the full laravel/ai prompt.
 */
class AiGeneratorFake extends SolarisFake
{
    use RepliesWithCannedResponses;

    public static function callerClass(): string
    {
        return AiGenerator::class;
    }

    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $response = $this->nextResponseOrFailure();

        $this->record([
            'prompt' => $prompt,
            'attachments' => $attachments->values()->all(),
            'provider' => $provider->name(),
            'model' => $model,
            'data' => is_array($response) ? $response : [],
        ]);

        return $this->answer($response);
    }
}
