<?php

namespace Statikbe\FilamentSolaris\Prompts\Presets;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Enums\Lab;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Prompts\AbstractPromptBuilder;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Support\PromptCallSettings;
use Statikbe\FilamentSolaris\Support\UserInput;

abstract class Preset extends AbstractPromptBuilder
{
    /**
     * @var Lab|array<string, string>|array<int, string>|string|null
     */
    protected Lab|array|string|null $presetProvider = null;

    protected ?string $presetModel = null;

    protected ?float $presetTemperature = null;

    protected ?int $presetMaxTokens = null;

    protected ?int $presetMaxSteps = null;

    protected ?float $presetTopP = null;

    protected ?bool $presetStrictSchema = null;

    /**
     * Create a new preset instance.
     */
    public static function make(): static
    {
        return new static;
    }

    /**
     * Set the provider (and optionally model) for this preset.
     *
     * @param  Lab|array<string, string>|array<int, string>|string  $provider
     */
    public function provider(Lab|array|string $provider, ?string $model = null): static
    {
        $this->presetProvider = $provider;

        if ($model !== null) {
            $this->presetModel = $model;
        }

        return $this;
    }

    /**
     * Get the preset-level provider.
     *
     * @return Lab|array<string, string>|array<int, string>|string|null
     */
    public function getProvider(): Lab|array|string|null
    {
        return $this->presetProvider;
    }

    /**
     * Get the preset-level model.
     */
    public function getModel(): ?string
    {
        return $this->presetModel;
    }

    public function temperature(?float $temperature): static
    {
        $this->presetTemperature = $temperature;

        return $this;
    }

    public function maxTokens(?int $maxTokens): static
    {
        $this->presetMaxTokens = $maxTokens;

        return $this;
    }

    public function maxSteps(?int $maxSteps): static
    {
        $this->presetMaxSteps = $maxSteps;

        return $this;
    }

    public function topP(?float $topP): static
    {
        $this->presetTopP = $topP;

        return $this;
    }

    public function strictSchema(?bool $strict = true): static
    {
        $this->presetStrictSchema = $strict;

        return $this;
    }

    public function getTemperature(): ?float
    {
        return $this->presetTemperature;
    }

    public function getMaxTokens(): ?int
    {
        return $this->presetMaxTokens;
    }

    public function getMaxSteps(): ?int
    {
        return $this->presetMaxSteps;
    }

    public function getStrictSchema(): ?bool
    {
        return $this->presetStrictSchema;
    }

    public function getTopP(): ?float
    {
        return $this->presetTopP;
    }

    /**
     * This preset's own settings, then those for its class in the config's
     * `preset_providers`. A model only goes with the provider it was set with.
     */
    public function callSettings(): PromptCallSettings
    {
        $config = FilamentSolaris::config()->getPresetProvider(static::class);
        $provider = $this->getProvider();

        return new PromptCallSettings(
            provider: $provider ?? $config['provider'],
            model: $provider === null ? $config['model'] : $this->getModel(),
            timeout: $config['timeout'],
            options: new GenerationOptions(
                temperature: $this->getTemperature() ?? $config['temperature'],
                maxTokens: $this->getMaxTokens() ?? $config['max_tokens'],
                maxSteps: $this->getMaxSteps() ?? $config['max_steps'],
                topP: $this->getTopP() ?? $config['top_p'],
                strictSchema: $this->getStrictSchema() ?? $config['strict_schema'],
            ),
        );
    }

    /**
     * The instruction by itself, for the generate side (spec 75): the engine adds
     * the records and the user input there.
     *
     * @param  array<string, mixed>  $userInput
     */
    public function renderInstruction(array $userInput = []): string
    {
        return trim($this->withChoices($userInput)->build('', [], []));
    }

    /**
     * This preset with what the user chose in its {@see defaultUserInput()}.
     * Return a copy: the same preset can be used for another run.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function withChoices(array $userInput): static
    {
        return $this;
    }

    /**
     * The Blade view path for this preset's prompt template.
     */
    abstract protected function promptView(): string;

    /**
     * Preset-specific variables passed to the Blade template.
     *
     * @return array<string, mixed>
     */
    abstract protected function viewData(): array;

    /**
     * {@inheritDoc}
     */
    public function defaultUserInput(): ?UserInput
    {
        return null;
    }

    /**
     * Resolve a configured output language to a human-readable name for the
     * prompt instruction.
     *
     * Accepts a locale code (`fr`, `nl`) — resolved to its English display
     * name (`French`, `Dutch`) so the instruction reads naturally — or a name
     * already in display form, which passes through unchanged. Mirrors the
     * `locale` → `localeName` resolution applied to the action locale.
     */
    protected function resolveLanguageName(?string $language): ?string
    {
        if ($language === null) {
            return null;
        }

        return FilamentSolaris::config()->resolveLocaleName($language, 'en');
    }

    /**
     * {@inheritDoc}
     */
    public function build(
        string|View $instruction,
        array $sourceData,
        array $factories,
        ?Model $record = null,
        ?string $locale = null,
        array $userInput = [],
    ): string {
        $data = $this->buildViewData($instruction, $sourceData, $factories, $record, $locale, $userInput);

        // Remove instruction — presets use their own promptView()
        unset($data['instruction']);

        $preset = $this->withChoices($userInput);

        return view($preset->promptView(), [
            ...$data,
            ...$preset->viewData(),
        ])->render();
    }
}
