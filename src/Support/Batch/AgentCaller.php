<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\File;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Support\SolarisPromptLogger;

/**
 * One structured agent call with timing + Solaris usage events, shared by the
 * inline path (AiGenerator::callAgent()) and the queued worker (ProcessChunkJob).
 *
 * On failure it dispatches SolarisResponseFailed and throws an AiException (a
 * non-AiException is wrapped, keeping the original as previous). On success it
 * dispatches SolarisResponseReceived with the provider/model the response names
 * (falling back to the requested ones) and laravel/ai's invocation id, and logs
 * the usage. A throwing listener or logger is report()ed and swallowed (see
 * safely()).
 */
final class AgentCaller
{
    /**
     * @param  array<int, File>  $files
     * @param  Lab|array<mixed>|string|null  $provider
     * @param  class-string  $actionClass
     *
     * @throws AiException
     */
    public static function call(
        SolarisAgent $agent,
        string $prompt,
        array $files,
        Lab|array|string|null $provider,
        ?string $model,
        ?int $timeout,
        string $actionName,
        string $actionClass,
        ?Authenticatable $user,
        ?object $livewire,
    ): StructuredAgentResponse {
        $startedAt = microtime(true);

        try {
            /** @var StructuredAgentResponse $response */
            $response = $agent->prompt($prompt, $files, $provider, $model, $timeout);
        } catch (\Throwable $original) {
            $e = $original instanceof AiException
                ? $original
                : new AiException($original->getMessage(), (int) $original->getCode(), $original);

            $durationMs = self::elapsedMs($startedAt);

            self::safely(fn () => SolarisResponseFailed::dispatch($actionName, $actionClass, $e, $provider, $model, $durationMs, $user, $livewire));

            throw $e;
        }

        $durationMs = self::elapsedMs($startedAt);

        // Report what was actually used (after any failover), not what was requested.
        $provider = $response->meta->provider ?? $provider;
        $model = $response->meta->model ?? $model;

        self::safely(fn () => SolarisResponseReceived::dispatch($actionName, $actionClass, $response->usage, $provider, $model, $durationMs, $user, $livewire, $response->invocationId));

        self::safely(fn () => SolarisPromptLogger::logUsage($actionName, $response->usage, $provider, $model, $durationMs));

        return $response;
    }

    /**
     * A throwing listener or logger is reported, never rethrown: it must not fail
     * a paid-for call, nor replace the AI exception a retry decides on.
     */
    private static function safely(\Closure $notify): void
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
