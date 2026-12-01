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
 * dispatches SolarisResponseReceived and logs the usage.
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

            SolarisResponseFailed::dispatch($actionName, $actionClass, $e, $provider, $model, self::elapsedMs($startedAt), $user, $livewire);

            throw $e;
        }

        $durationMs = self::elapsedMs($startedAt);

        SolarisResponseReceived::dispatch($actionName, $actionClass, $response->usage, $provider, $model, $durationMs, $user, $livewire);

        SolarisPromptLogger::logUsage($actionName, $response->usage, $provider, $model, $durationMs);

        return $response;
    }

    private static function elapsedMs(float $startedAt): int
    {
        return (int) ((microtime(true) - $startedAt) * 1000);
    }
}
