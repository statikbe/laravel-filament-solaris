<?php

namespace Statikbe\FilamentSolaris\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Support\AiCaller;

/**
 * Dispatched when a Solaris AI call raises an AiException.
 *
 * Parallel to {@see SolarisResponseReceived} for monitoring + alerting.
 * Useful for catching rate limits, provider outages, and configuration
 * errors in production without tailing logs.
 *
 * Dispatched on a failed AI call by {@see AiCaller::call()}, used by
 * {@see SolarisAction::executeAiCall()} (which then sends the action-specific
 * error notification and returns null to its caller), the inline
 * {@see AiGenerator} and the queued worker (which rethrow it).
 *
 * There is no response on failure, so `provider` / `model` are the requested
 * values (possibly a provider list or null).
 */
final class SolarisResponseFailed
{
    use Dispatchable;

    /**
     * @param  class-string  $actionClass  the dispatching action, or the AiGenerator service when headless
     * @param  Lab|array<string, string>|array<int, string>|string|null  $provider
     */
    public function __construct(
        public readonly string $actionName,
        public readonly string $actionClass,
        public readonly AiException $exception,
        public readonly Lab|array|string|null $provider,
        public readonly ?string $model,
        public readonly int $durationMs,
        public readonly ?Authenticatable $user,
        public readonly ?object $livewireComponent,
    ) {}
}
