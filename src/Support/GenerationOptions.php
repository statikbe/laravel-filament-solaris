<?php

namespace Statikbe\FilamentSolaris\Support;

use InvalidArgumentException;
use Laravel\Ai\Enums\Lab;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Concerns\HasGenerationOptions;
use Statikbe\FilamentSolaris\Concerns\HasPromptPipeline;

/**
 * Resolved text-generation options for a single AI call.
 *
 * Built by {@see HasGenerationOptions::resolveGenerationOptions()}
 * (and the preset-aware override in {@see HasPromptPipeline}),
 * then pushed onto the agent via {@see self::applyTo()}.
 *
 * Any option resolved to null is a no-op on the agent — laravel/ai falls back
 * to its own #[Temperature] / #[MaxTokens] / #[MaxSteps] / #[TopP] attributes
 * and ultimately to provider defaults.
 */
final readonly class GenerationOptions
{
    /**
     * @param  bool|null  $strictSchema  the provider has to follow the schema (spec 73); null or false: it is a hint
     * @param  array<array-key, mixed>  $providerOptions  passed on to the provider as they are: an array of options by laravel/ai driver name
     */
    public function __construct(
        public ?float $temperature = null,
        public ?int $maxTokens = null,
        public ?int $maxSteps = null,
        public ?float $topP = null,
        public ?bool $strictSchema = null,
        public array $providerOptions = [],
    ) {
        PlainValues::assert($providerOptions, 'providerOptions()');

        foreach ($providerOptions as $provider => $options) {
            if (! is_array($options) || ! self::isProvider($provider)) {
                throw new InvalidArgumentException("providerOptions() takes options by provider, as ['openai' => [...]]; `{$provider}` is not a laravel/ai driver (or an OpenAI-compatible connection) with an array of options.");
            }
        }
    }

    /** These options, and the other ones for what they leave open. */
    public function orElse(self $other): self
    {
        return new self(
            $this->temperature ?? $other->temperature,
            $this->maxTokens ?? $other->maxTokens,
            $this->maxSteps ?? $other->maxSteps,
            $this->topP ?? $other->topP,
            $this->strictSchema ?? $other->strictSchema,
            $this->providerOptions ?: $other->providerOptions,
        );
    }

    /** A copy with these two settings. */
    public function with(?bool $strictSchema, array $providerOptions): self
    {
        return new self($this->temperature, $this->maxTokens, $this->maxSteps, $this->topP, $strictSchema, $providerOptions);
    }

    /**
     * Push the options onto the agent. Returns the agent for fluent chaining.
     */
    public function applyTo(SolarisAgent $agent): SolarisAgent
    {
        return $agent
            ->withTemperature($this->temperature)
            ->withMaxTokens($this->maxTokens)
            ->withMaxSteps($this->maxSteps)
            ->withTopP($this->topP)
            ->withProviderOptions($this->providerOptions);
    }

    /**
     * A driver of laravel/ai or of the app's own, or the connection of a driver
     * that laravel/ai asks options for by connection: one app can have several.
     */
    private static function isProvider(int|string $name): bool
    {
        $connections = (array) config('ai.providers', []);

        return Lab::tryFrom((string) $name) !== null
            || in_array($name, array_column($connections, 'driver'), true)
            // By name: not every laravel/ai we support has both as a case of Lab.
            || in_array($connections[$name]['driver'] ?? null, ['openai-compatible', 'open-responses'], true);
    }
}
