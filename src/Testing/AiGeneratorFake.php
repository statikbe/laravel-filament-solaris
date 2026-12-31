<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Files\File;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Statikbe\FilamentSolaris\Support\AiCallDescriptor;
use Statikbe\FilamentSolaris\Testing\Concerns\RepliesWithCannedResponses;

/**
 * Fake for headless {@see AiGenerator} runs (inline and on the sync queue):
 * answers the AI calls a generator starts outside a Filament action. Calls from
 * an action are answered by that action's own fake.
 *
 * Each call is recorded with its name, user input and rows (from the call's
 * {@see AiCallDescriptor}), prompt, attachments, provider and model; use
 * {@see assertPrompted()} to inspect the full laravel/ai prompt.
 */
class AiGeneratorFake extends SolarisFake
{
    use RepliesWithCannedResponses;

    public static function callerClass(): string
    {
        return AiGenerator::class;
    }

    protected function activated(): void
    {
        $this->fakeReviewFilesDisk();
    }

    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $response = $this->nextResponseOrFailure();

        $call = AiCallContext::descriptor();

        $this->record([
            'name' => $call?->name,
            'userInput' => $call->userInput ?? [],
            'rows' => $call->rows ?? [],
            'prompt' => $prompt,
            'attachments' => $attachments->values()->all(),
            'provider' => $provider->name(),
            'model' => $model,
            'data' => is_array($response) ? $response : [],
        ]);

        return $this->answer($response);
    }

    /**
     * Assert that at least one call's user input satisfies the callback.
     *
     * @param  Closure(array<string, mixed>): bool  $callback
     */
    public function assertCalledWithUserInput(Closure $callback): void
    {
        $this->assertACallMatches('userInput', $callback);
    }

    /**
     * Assert that at least one call's attachments satisfy the callback.
     *
     * @param  Closure(array<int, File>): bool  $callback
     */
    public function assertCalledWithAttachments(Closure $callback): void
    {
        $this->assertACallMatches('attachments', $callback);
    }

    /**
     * Assert that at least one call's rows (as sent to the AI, with `_index`)
     * satisfy the callback.
     *
     * @param  Closure(array<int, array<string, mixed>>): bool  $callback
     */
    public function assertCalledWithRows(Closure $callback): void
    {
        $this->assertACallMatches('rows', $callback);
    }

    private function assertACallMatches(string $key, Closure $callback): void
    {
        $this->assertCalled();

        foreach ($this->calls as $call) {
            if ($callback($call[$key]) === true) {
                return;
            }
        }

        Assert::fail(static::failureMessage('No '.static::callerLabel()." call matched the {$key} callback."));
    }
}
