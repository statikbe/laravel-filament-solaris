<?php

namespace Statikbe\FilamentSolaris\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Responses\Data\Usage;

/**
 * Dispatched after a Solaris AI call returns successfully.
 *
 * Carries the Usage object from laravel/ai plus the Solaris-specific
 * context (action name, action class, livewire component, authenticated
 * user) so apps can persist usage records, build per-user/per-action
 * dashboards, enforce budgets, etc.
 *
 * The event deliberately does NOT carry the prompt, response, or source
 * field values. Those are large, may contain PII, and would balloon
 * listener storage. Consumers that need the prompt can use
 * `SolarisPromptLogger`'s log output instead.
 *
 * `provider` / `model` are the ones the response says were used (after any
 * failover); they fall back to the requested values (possibly a provider list
 * or null) when the response does not name them, e.g. under Solaris's own fakes.
 */
final class SolarisResponseReceived
{
    use Dispatchable;

    /**
     * @param  class-string  $actionClass  the dispatching action, or the AiGenerator service when headless
     * @param  Lab|array<string, string>|array<int, string>|string|null  $provider
     * @param  ?string  $invocationId  laravel/ai's invocation id for agent calls (null for image / transcription calls and fakes)
     */
    public function __construct(
        public readonly string $actionName,
        public readonly string $actionClass,
        public readonly Usage $usage,
        public readonly Lab|array|string|null $provider,
        public readonly ?string $model,
        public readonly int $durationMs,
        public readonly ?Authenticatable $user,
        public readonly ?object $livewireComponent,
        public readonly ?string $invocationId = null,
    ) {}
}
