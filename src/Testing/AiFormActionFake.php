<?php

namespace Statikbe\FilamentSolaris\Testing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\File;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Statikbe\FilamentSolaris\Support\AiCallDescriptor;
use Statikbe\FilamentSolaris\Support\GenerationOptions;

/**
 * Fake for {@see AiFormAction} (and subclasses). The pipeline call and the
 * preview's refinement turns are answered through laravel/ai's fake, so the
 * real generator, agent, events, sanitizing and error notifications run.
 */
class AiFormActionFake extends SolarisFake
{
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

    /**
     * @var array<int, array<string, mixed>>
     */
    protected array $refinementResponses = [];

    /**
     * @var array<int, array{name: string, message: string, attachments: array<int, mixed>}>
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
     * @internal A fake that answers with the given response but is not
     * registered for {@see AiFormAction}: another fake uses it to shape and
     * record the replies to its own action's text calls.
     *
     * @param  array<string, mixed>  $defaultResponse
     */
    public static function unregistered(array $defaultResponse = []): static
    {
        $fake = new static;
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

        return $fake;
    }

    public static function callerClass(): string
    {
        return AiFormAction::class;
    }

    /**
     * Answer the action's call, as described by the call's {@see AiCallDescriptor}:
     * a refinement turn is recorded as a refinement and answered from the
     * fakeRefinement() queue (else the action's response); the pipeline call is
     * recorded as a call and answered with the action's response. A simulated
     * error or timeout throws, so the real error path runs.
     */
    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $call = AiCallContext::descriptor();
        $name = $call->name ?? static::callerLabel();
        $files = $attachments->values()->all();

        if ($call?->refinement) {
            $this->recordRefinementCall($name, $call->prompt ?? $prompt, $files);
        } else {
            $this->recordCall(
                $name,
                $call->sourceData ?? [],
                $call->prompt ?? $prompt,
                $call?->provider,
                $call?->model,
                $call?->timeout,
                $call->options ?? new GenerationOptions,
                $files,
            );
        }

        if ($this->shouldSimulateError()) {
            throw new AiException($this->getErrorMessage());
        }

        if ($this->shouldSimulateTimeout()) {
            // As a provider's timeout arrives, so the user sees the text of one.
            throw new AiException(filament_solaris_trans('notifications.timeout'), 0, new ConnectionException('Operation timed out'));
        }

        return ($call?->refinement ? $this->resolveRefinement($name) : $this->resolve($name)) ?? [];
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
