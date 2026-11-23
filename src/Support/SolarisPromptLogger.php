<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Responses\Data\Usage;
use Psr\Log\LoggerInterface;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Contracts\ComponentFactory;
use Statikbe\FilamentSolaris\Events\SolarisOptionMatched;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

class SolarisPromptLogger
{
    /**
     * Log the composed prompt and factory schema when prompt logging is enabled.
     *
     * @param  array<string, ComponentFactory>  $factories
     */
    public static function log(string $prompt, array $factories): void
    {
        static::logPrompt($prompt, FactorySchema::resolver($factories));
    }

    /**
     * Log the composed prompt and the schema a resolver closure produces, when
     * prompt logging is enabled. A null resolver logs an empty schema.
     *
     * @param  (Closure(JsonSchemaTypeFactory): array<string, Type>)|null  $schemaResolver
     */
    public static function logPrompt(string $prompt, ?Closure $schemaResolver): void
    {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        $responseSchema = $schemaResolver === null
            ? []
            : collect($schemaResolver(new JsonSchemaTypeFactory))
                ->map(fn (Type $type): array => $type->toArray())
                ->all();

        static::logger()->debug('Filament Solaris — Prompt', [
            'prompt' => $prompt,
            'schema' => $responseSchema,
        ]);
    }

    /**
     * Log the actual agent schema sent to the LLM provider.
     */
    public static function logAgentSchema(Agent $agent): void
    {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        if (! $agent instanceof HasStructuredOutput) {
            return;
        }

        $schema = new JsonSchemaTypeFactory;
        $agentSchema = collect($agent->schema($schema))
            ->map(fn (Type $type): array => $type->toArray())
            ->all();

        static::logger()->debug('Filament Solaris — Agent Schema', [
            'agent' => get_class($agent),
            'schema' => $agentSchema,
        ]);
    }

    /**
     * Log the AI response.
     *
     * @param  array<string, mixed>  $aiResponse
     */
    public static function logResponse(array $aiResponse, ?string $conversationId = null): void
    {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        $context = ['response' => $aiResponse];

        if ($conversationId !== null) {
            $context['conversationId'] = $conversationId;
        }

        static::logger()->debug('Filament Solaris — Response', $context);
    }

    /**
     * Log an image generation prompt.
     */
    public static function logImagePrompt(string $prompt, ?string $size, ?string $quality, mixed $provider, ?string $model): void
    {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        static::logger()->debug('Filament Solaris — Image Prompt', array_filter([
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality,
            'provider' => $provider instanceof \BackedEnum ? $provider->value : $provider,
            'model' => $model,
        ]));
    }

    /**
     * Log an image generation response.
     */
    public static function logImageResponse(int $imageCount, ?string $mime): void
    {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        static::logger()->debug('Filament Solaris — Image Response', [
            'images' => $imageCount,
            'mime' => $mime,
        ]);
    }

    /**
     * Log the image target handler and result.
     */
    public static function logImageWrite(string $handler, string $targetField): void
    {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        static::logger()->debug('Filament Solaris — Image Write', [
            'handler' => $handler,
            'targetField' => $targetField,
        ]);
    }

    /**
     * Log the token usage + duration for an AI call.
     *
     * Called from {@see SolarisAction::executeAiCall()}
     * after a successful response. Same gating as the other log methods —
     * silent unless `prompt_logging.enabled` is true.
     */
    public static function logUsage(string $actionName, Usage $usage, mixed $provider, ?string $model, int $durationMs): void
    {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        static::logger()->debug('Filament Solaris — Usage', array_filter([
            'action' => $actionName,
            'provider' => $provider instanceof \BackedEnum ? $provider->value : $provider,
            'model' => $model,
            'duration_ms' => $durationMs,
            'usage' => $usage->toArray(),
        ], fn ($value): bool => $value !== null));
    }

    /**
     * Log an inexact option match (substring / fuzzy) for dev visibility.
     *
     * The prod-grade signal is the {@see SolarisOptionMatched}
     * event; this is the dev-time complement, gated behind `prompt_logging.enabled`
     * like the other log methods.
     */
    public static function logOptionMatch(
        ?string $field,
        string $aiValue,
        string|int $matchedKey,
        string $matchedLabel,
        string $strategy,
        ?int $distance,
    ): void {
        if (! FilamentSolaris::config()->isPromptLoggingEnabled()) {
            return;
        }

        static::logger()->debug('Filament Solaris — Option Match', array_filter([
            'field' => $field,
            'ai_value' => $aiValue,
            'matched_key' => $matchedKey,
            'matched_label' => $matchedLabel,
            'strategy' => $strategy,
            'distance' => $distance,
        ], fn ($value): bool => $value !== null));
    }

    /**
     * Resolve the logger instance.
     */
    protected static function logger(): LoggerInterface
    {
        return FilamentSolaris::getLogger()
            ?? Log::channel(FilamentSolaris::config()->getPromptLoggingChannel());
    }
}
