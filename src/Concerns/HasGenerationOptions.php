<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Support\GenerationOptions;

/**
 * Shared text-generation option setters + resolution + application.
 *
 * Used by {@see HasPromptPipeline} (which overrides resolveGenerationOptions()
 * for preset-aware fallback) and by {@see AiGenerateAction}.
 *
 * Setters accept Closure for runtime resolution via Filament's evaluate().
 * The base resolveGenerationOptions() falls back action → config default → null
 * (where null lets laravel/ai use its own #[Temperature] / provider defaults).
 */
trait HasGenerationOptions
{
    protected float|int|Closure|null $temperature = null;

    protected int|Closure|null $maxTokens = null;

    protected int|Closure|null $maxSteps = null;

    protected float|int|Closure|null $topP = null;

    protected bool|Closure|null $strictSchema = null;

    /** @var array<string, array<string, mixed>>|Closure */
    protected array|Closure $providerOptions = [];

    /**
     * Make the provider follow the response schema to the letter (spec 73):
     * OpenAI and others treat it as a hint otherwise. Not every model supports
     * it. Updating records, the AI can't empty a nullable column then.
     */
    public function strictSchema(bool|Closure $strict = true): static
    {
        $this->strictSchema = $strict;

        return $this;
    }

    /**
     * Options of the provider's own API, by laravel/ai driver name, e.g.
     * `['openai' => ['reasoning' => ['effort' => 'low']]]`. Passed on as they are,
     * over what laravel/ai sends; after a failover only that provider's own.
     *
     * @param  array<string, array<string, mixed>>|Closure  $options
     */
    public function providerOptions(array|Closure $options): static
    {
        $this->providerOptions = $options;

        return $this;
    }

    public function temperature(float|int|Closure|null $temperature): static
    {
        $this->temperature = $temperature;

        return $this;
    }

    public function maxTokens(int|Closure|null $maxTokens): static
    {
        $this->maxTokens = $maxTokens;

        return $this;
    }

    public function maxSteps(int|Closure|null $maxSteps): static
    {
        $this->maxSteps = $maxSteps;

        return $this;
    }

    public function topP(float|int|Closure|null $topP): static
    {
        $this->topP = $topP;

        return $this;
    }

    /**
     * Resolve text-generation options for the AI call.
     *
     * Default chain per option (highest to lowest):
     * 1. Action setter
     * 2. Config default_{temperature|max_tokens|max_steps|top_p|strict_schema}
     * 3. null (laravel/ai falls back to its own attribute defaults)
     *
     * Consumers with richer chains (e.g. preset-aware) override this.
     */
    protected function resolveGenerationOptions(): GenerationOptions
    {
        $config = FilamentSolaris::config();

        $temperature = $this->evaluate($this->temperature) ?? $config->getDefaultTemperature();
        $maxTokens = $this->evaluate($this->maxTokens) ?? $config->getDefaultMaxTokens();
        $maxSteps = $this->evaluate($this->maxSteps) ?? $config->getDefaultMaxSteps();
        $topP = $this->evaluate($this->topP) ?? $config->getDefaultTopP();

        return new GenerationOptions(
            temperature: $temperature !== null ? (float) $temperature : null,
            maxTokens: $maxTokens,
            maxSteps: $maxSteps,
            topP: $topP !== null ? (float) $topP : null,
            strictSchema: $this->evaluate($this->strictSchema) ?? $config->getDefaultStrictSchema(),
            providerOptions: $this->evaluate($this->providerOptions) ?? [],
        );
    }
}
