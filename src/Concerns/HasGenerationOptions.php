<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Prompts\Presets\Preset;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Support\PromptCallSettings;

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
     * Chain per option (highest to lowest):
     * 1. Action setter
     * 2. The prompt's own: {@see Preset::callSettings()}
     * 3. Config default_{temperature|max_tokens|max_steps|top_p|strict_schema}
     * 4. null (laravel/ai falls back to its own attribute defaults)
     */
    protected function resolveGenerationOptions(): GenerationOptions
    {
        $config = FilamentSolaris::config();
        $temperature = $this->evaluate($this->temperature);
        $topP = $this->evaluate($this->topP);

        $own = new GenerationOptions(
            temperature: $temperature !== null ? (float) $temperature : null,
            maxTokens: $this->evaluate($this->maxTokens),
            maxSteps: $this->evaluate($this->maxSteps),
            topP: $topP !== null ? (float) $topP : null,
            strictSchema: $this->evaluate($this->strictSchema),
            providerOptions: $this->evaluate($this->providerOptions) ?? [],
        );

        return $own->orElse($this->promptCallSettings()->options)->orElse(new GenerationOptions(
            temperature: $config->getDefaultTemperature(),
            maxTokens: $config->getDefaultMaxTokens(),
            maxSteps: $config->getDefaultMaxSteps(),
            topP: $config->getDefaultTopP(),
            strictSchema: $config->getDefaultStrictSchema(),
        ));
    }

    /** {@see SolarisAction::promptCallSettings()} */
    abstract protected function promptCallSettings(): PromptCallSettings;
}
