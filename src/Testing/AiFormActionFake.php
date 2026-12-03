<?php

namespace Statikbe\FilamentSolaris\Testing;

use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\File;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Support\GenerationOptions;

/**
 * Fake for {@see AiFormAction} (and subclasses). The pipeline call is answered
 * through laravel/ai's fake, so the real generator, events and sanitizing run.
 */
class AiFormActionFake extends SolarisFake
{
    /**
     * The pipeline call about to be made, set by the action; completed with the
     * call's attachments and recorded when the call reaches {@see reply()}.
     *
     * @var array{name: string, sourceData: array<string, mixed>, prompt: string, provider: Lab|array<int|string, string>|string|null, model: ?string, timeout: ?int, options: GenerationOptions}|null
     */
    protected ?array $pendingCall = null;

    /**
     * @var array<string, mixed>
     */
    protected array $defaultResponse = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    protected array $actionResponses = [];

    protected ?string $errorMessage = null;

    protected bool $simulateTimeout = false;

    protected bool $partialMode = false;

    protected ?string $currentActionName = null;

    /**
     * @var array<int, array<string, mixed>>
     */
    protected array $refinementResponses = [];

    /**
     * @var array<int, array{name: string, message: string}>
     */
    protected array $refinementCalls = [];

    /**
     * Activate the fake with a default response.
     *
     * @param  array<string, mixed>  $defaultResponse
     */
    public static function activate(array $defaultResponse = []): static
    {
        $fake = parent::activate();
        $fake->defaultResponse = $defaultResponse;

        return $fake;
    }

    /**
     * Activate with an error simulation.
     */
    public static function activateError(string $message = 'AI service error'): static
    {
        $fake = parent::activate();
        $fake->errorMessage = $message;

        return $fake;
    }

    /**
     * Activate with a timeout simulation.
     */
    public static function activateTimeout(): static
    {
        $fake = parent::activate();
        $fake->simulateTimeout = true;

        return $fake;
    }

    /**
     * Activate with a partial failure simulation.
     *
     * @param  array<string, mixed|null>  $response
     */
    public static function activatePartial(array $response): static
    {
        $fake = parent::activate();
        $fake->defaultResponse = $response;
        $fake->partialMode = true;

        return $fake;
    }

    public static function callerClass(): string
    {
        return AiFormAction::class;
    }

    /**
     * Describe the pipeline call the action is about to make; recorded once the
     * call reaches the fake.
     *
     * @param  array<string, mixed>  $sourceData
     * @param  Lab|array<int|string, string>|string|null  $provider
     */
    public function expectCall(string $actionName, array $sourceData, string $prompt, Lab|array|string|null $provider, ?string $model, ?int $timeout, GenerationOptions $options): void
    {
        $this->pendingCall = [
            'name' => $actionName,
            'sourceData' => $sourceData,
            'prompt' => $prompt,
            'provider' => $provider,
            'model' => $model,
            'timeout' => $timeout,
            'options' => $options,
        ];
    }

    /**
     * Answer the pipeline call: record it, then throw on a simulated error or
     * timeout, or return the canned response.
     */
    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $call = $this->pendingCall ?? [
            'name' => static::callerLabel(),
            'sourceData' => [],
            'prompt' => $prompt,
            'provider' => null,
            'model' => null,
            'timeout' => null,
            'options' => new GenerationOptions,
        ];
        $this->pendingCall = null;

        $this->recordCall(
            $call['name'],
            $call['sourceData'],
            $call['prompt'],
            $call['provider'],
            $call['model'],
            $call['timeout'],
            $call['options'],
            $attachments->values()->all(),
        );

        $failure = match (true) {
            $this->shouldSimulateError() => $this->getErrorMessage(),
            $this->shouldSimulateTimeout() => filament_solaris_trans('notifications.timeout'),
            default => null,
        };

        if ($failure !== null) {
            throw new AiException($failure);
        }

        return $this->resolve($call['name']) ?? [];
    }

    /**
     * Resolve the response for a given action name.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(string $actionName): ?array
    {
        return $this->actionResponses[$actionName] ?? $this->defaultResponse;
    }

    /**
     * Record a call to an AI action.
     *
     * @param  array<string, mixed>  $sourceData
     * @param  Lab|array<string, string>|array<int, string>|string|null  $provider
     * @param  array<File>  $attachments
     */
    public function recordCall(string $actionName, array $sourceData, string $prompt, Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null, ?GenerationOptions $options = null, array $attachments = []): void
    {
        $this->record([
            'name' => $actionName,
            'sourceData' => $sourceData,
            'prompt' => $prompt,
            'provider' => $provider,
            'model' => $model,
            'timeout' => $timeout,
            'options' => $options ?? new GenerationOptions,
            'attachments' => $attachments,
        ]);
    }

    /**
     * Check if the fake should simulate an error.
     */
    public function shouldSimulateError(): bool
    {
        return $this->errorMessage !== null;
    }

    /**
     * Get the error message for simulation.
     */
    public function getErrorMessage(): string
    {
        return $this->errorMessage ?? 'AI service error';
    }

    /**
     * Check if the fake should simulate a timeout.
     */
    public function shouldSimulateTimeout(): bool
    {
        return $this->simulateTimeout;
    }

    /**
     * Queue a response for a refinement turn.
     *
     * @param  array<string, mixed>  $response
     */
    public function fakeRefinement(array $response): static
    {
        $this->refinementResponses[] = $response;

        return $this;
    }

    /**
     * Resolve the response for a refinement call.
     *
     * @return array<string, mixed>|null
     */
    public function resolveRefinement(string $actionName): ?array
    {
        if (! empty($this->refinementResponses)) {
            return array_shift($this->refinementResponses);
        }

        return $this->resolve($actionName);
    }

    /**
     * Record a refinement call.
     *
     * @param  array<int, mixed>  $attachments
     */
    public function recordRefinementCall(string $actionName, string $message, array $attachments = []): void
    {
        $this->refinementCalls[] = [
            'name' => $actionName,
            'message' => $message,
            'attachments' => $attachments,
        ];
    }

    /**
     * Assert that at least one AI action was called.
     */
    public function assertCalled(): void
    {
        Assert::assertNotEmpty(
            $this->calls,
            'Expected an AiFormAction to be called, but none was.'
        );
    }

    /**
     * Assert with a callback on call data.
     */
    public function assertCalledWith(\Closure $callback): void
    {
        $this->assertCalled();

        $lastCall = end($this->calls);
        $callback(
            $lastCall['sourceData'],
            $lastCall['prompt'],
            $lastCall['provider'] ?? null,
            $lastCall['model'] ?? null,
            $lastCall['timeout'] ?? null,
            $lastCall['options'] ?? [
                'temperature' => null,
                'max_tokens' => null,
                'max_steps' => null,
                'top_p' => null,
            ],
            $lastCall['attachments'] ?? [],
        );
    }

    /**
     * Assert that no AI action was called.
     */
    public function assertNotCalled(): void
    {
        Assert::assertEmpty(
            $this->calls,
            'Expected no AiFormAction to be called, but '.count($this->calls).' were.'
        );
    }

    /**
     * Assert the number of calls.
     */
    public function assertCalledTimes(int $count): void
    {
        Assert::assertCount(
            $count,
            $this->calls,
            "Expected AiFormAction to be called {$count} times, but was called ".count($this->calls).' times.'
        );
    }

    /**
     * Assert that at least one refinement was made.
     */
    public function assertRefined(): void
    {
        Assert::assertNotEmpty(
            $this->refinementCalls,
            'Expected a refinement call, but none was made.'
        );
    }

    /**
     * Assert with a callback on the last refinement call.
     */
    public function assertRefinedWith(\Closure $callback): void
    {
        $this->assertRefined();

        $lastCall = end($this->refinementCalls);
        $callback($lastCall['message'], $lastCall['attachments'] ?? []);
    }

    /**
     * Assert the number of refinement calls.
     */
    public function assertRefinedTimes(int $count): void
    {
        Assert::assertCount(
            $count,
            $this->refinementCalls,
            "Expected {$count} refinement calls, but got ".count($this->refinementCalls).'.'
        );
    }
}
