<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\ImageResponse;
use Laravel\Ai\Responses\TranscriptionResponse;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Generation\AiGenerator;

/**
 * Every Solaris AI call (text, structured, image, transcription) goes through
 * here: the actions ({@see SolarisAction::executeAiCall()}), the inline
 * generator and the queued worker.
 *
 * It runs the call inside {@see AiCallContext} with the calling class (see
 * callerFor()), so the test fakes can answer it, and only the call itself:
 * a handler or hook making its own AI call does not inherit the caller.
 *
 * On failure it dispatches SolarisResponseFailed with the requested
 * provider/model and throws an AiException (a non-AiException is wrapped,
 * keeping the original as previous). On success it dispatches
 * SolarisResponseReceived with the provider/model the response's meta names
 * (falling back to the requested ones) and laravel/ai's invocation id for
 * agent responses, and logs the usage. A throwing listener or logger is
 * report()ed and swallowed (see safely()).
 */
final class AiCaller
{
    /**
     * @template TResponse
     *
     * @param  Closure(): TResponse  $call  the provider call itself
     * @param  class-string  $actionClass  the dispatching action, or the generator's source class when headless
     * @param  Lab|array<mixed>|string|null  $provider  the requested provider (event + log)
     * @param  ?AiCallDescriptor  $descriptor  what the call is about, for the test fakes
     * @return TResponse
     *
     * @throws AiException
     */
    public static function call(
        Closure $call,
        string $actionName,
        string $actionClass,
        Lab|array|string|null $provider,
        ?string $model,
        ?Authenticatable $user,
        ?object $livewire,
        ?AiCallDescriptor $descriptor = null,
    ): mixed {
        $startedAt = microtime(true);

        try {
            $response = AiCallContext::run(self::callerFor($actionClass), $call, $descriptor);
        } catch (\Throwable $original) {
            // Every Throwable, not just AiException: providers can leak a raw
            // RequestException past laravel/ai's failover wrapper.
            $e = $original instanceof AiException
                ? $original
                : new AiException($original->getMessage(), (int) $original->getCode(), $original);

            $durationMs = self::elapsedMs($startedAt);

            self::safely(fn () => SolarisResponseFailed::dispatch($actionName, $actionClass, $e, $provider, $model, $durationMs, $user, $livewire));

            throw $e;
        }

        $durationMs = self::elapsedMs($startedAt);
        $usage = self::extractUsage($response);

        if ($usage !== null) {
            // Report what was actually used (after any failover), not what was requested.
            $provider = $response->meta->provider ?? $provider;
            $model = $response->meta->model ?? $model;
            $invocationId = $response instanceof AgentResponse ? $response->invocationId : null;

            self::safely(fn () => SolarisResponseReceived::dispatch($actionName, $actionClass, $usage, $provider, $model, $durationMs, $user, $livewire, $invocationId));

            self::safely(fn () => SolarisPromptLogger::logUsage($actionName, $usage, $provider, $model, $durationMs));
        }

        return $response;
    }

    /**
     * The class a call runs as: the action itself (its concrete class), or
     * {@see AiGenerator} for a headless run, whatever event-source class it
     * was given.
     *
     * @return class-string
     */
    public static function callerFor(string $actionClass): string
    {
        return is_a($actionClass, SolarisAction::class, true) ? $actionClass : AiGenerator::class;
    }

    /**
     * The laravel/ai Usage of a response, if it carries one. Anything else
     * skips the success event.
     */
    private static function extractUsage(mixed $response): ?Usage
    {
        return match (true) {
            $response instanceof AgentResponse,
            $response instanceof ImageResponse,
            $response instanceof TranscriptionResponse => $response->usage,
            default => null,
        };
    }

    /**
     * A throwing listener or logger is reported, never rethrown: it must not fail
     * a paid-for call, nor replace the AI exception a retry decides on.
     */
    private static function safely(Closure $notify): void
    {
        try {
            $notify();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function elapsedMs(float $startedAt): int
    {
        return (int) ((microtime(true) - $startedAt) * 1000);
    }
}
