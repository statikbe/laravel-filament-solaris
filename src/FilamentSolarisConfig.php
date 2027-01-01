<?php

namespace Statikbe\FilamentSolaris;

use Illuminate\Contracts\Support\Htmlable;
use Laravel\Ai\Enums\Lab;
use Locale;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris as FilamentSolarisFacade;
use Statikbe\FilamentSolaris\Support\Batch\BatchCompletionHandler;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;

class FilamentSolarisConfig
{
    /**
     * Get a config value prefixed with the package name.
     */
    private function packageConfig(string $key, mixed $default = null): mixed
    {
        return config(FilamentSolarisServiceProvider::PACKAGE_NAME.'.'.$key, $default);
    }

    /**
     * Resolve a config value, consulting the current Filament panel's
     * {@see FilamentSolarisPlugin} (if registered + overriding this key)
     * before falling back to global `config/filament-solaris.php`.
     *
     * Using an explicit `hasOverride()` check rather than `??` so a plugin
     * that explicitly overrides a key to `null` (e.g. clearing a default)
     * is honoured, not silently bypassed.
     */
    private function resolveConfig(string $key, mixed $default = null): mixed
    {
        $plugin = FilamentSolarisPlugin::current();

        if ($plugin !== null && $plugin->hasOverride($key)) {
            return $plugin->getOverride($key);
        }

        return $this->packageConfig($key, $default);
    }

    /**
     * Get the factory map from config.
     *
     * @return array<class-string, class-string>
     */
    public function getFactoryMap(): array
    {
        return $this->packageConfig('factories', []);
    }

    /**
     * Get the max options threshold for Select/CheckboxList.
     */
    public function getMaxOptions(): int
    {
        return (int) $this->packageConfig('max_options', 100);
    }

    /**
     * Whether the Levenshtein fuzzy fallback is enabled for option matching.
     */
    public function isOptionFuzzyMatchingEnabled(): bool
    {
        return (bool) $this->resolveConfig('option_matching.fuzzy', true);
    }

    /**
     * Max edit distance for a fuzzy option match, as a fraction of the longer
     * string's length.
     */
    public function getOptionFuzzyThreshold(): float
    {
        return (float) $this->resolveConfig('option_matching.fuzzy_threshold', 0.25);
    }

    /**
     * Minimum value/label length below which fuzzy matching is skipped.
     */
    public function getOptionFuzzyMinLength(): int
    {
        return (int) $this->resolveConfig('option_matching.fuzzy_min_length', 4);
    }

    /**
     * The icon overrides from `config('filament-solaris.icons')`, keyed by
     * {@see Enums\SolarisIcon} value. Global only: registered as Filament icon
     * aliases at boot, so a panel plugin cannot override them.
     *
     * @return array<string, string|\BackedEnum|Htmlable>
     */
    public function getIconOverrides(): array
    {
        return (array) $this->packageConfig('icons', []);
    }

    /**
     * Get the default tone.
     */
    public function getDefaultTone(): string
    {
        return (string) $this->resolveConfig('default_tone', 'neutral');
    }

    /**
     * Get the supported locales as a flat array of locale codes.
     *
     * Fallback chain: runtime (setLocales) → package config → app.supported_locales → [app.locale]
     *
     * Supports both flat arrays (['en', 'nl']) and key-value arrays (['en' => 'English']).
     * When a key-value array is provided, the keys are returned.
     *
     * @return array<int, string>
     */
    public function getSupportedLocales(): array
    {
        $locales = $this->resolveRawLocales();

        // Key-value array: keys are locale codes
        if (! array_is_list($locales)) {
            return array_keys($locales);
        }

        return $locales;
    }

    /**
     * Get a locale → display name map for all supported locales.
     *
     * Display names are resolved in order:
     * 1. Key-value array values (if configured as ['en' => 'English'])
     * 2. Translation file (languages key)
     * 3. intl extension (Locale::getDisplayLanguage)
     * 4. Raw locale code as fallback
     *
     * @return array<string, string>
     */
    public function getSupportedLocaleOptions(): array
    {
        $locales = $this->resolveRawLocales();
        $translations = filament_solaris_trans('languages');
        $translations = is_array($translations) ? $translations : [];

        // Key-value array: values are display names
        if (! array_is_list($locales)) {
            /** @var array<string, string> $locales */
            return $locales;
        }

        return collect($locales)
            ->mapWithKeys(fn (string $locale) => [
                $locale => $translations[$locale] ?? $this->resolveLocaleName($locale),
            ])
            ->all();
    }

    /**
     * Resolve a locale code to a human-readable display name.
     *
     * Resolution order: translation file → intl extension → raw locale code.
     */
    public function resolveLocaleName(string $locale, ?string $inLocale = null): string
    {
        $translations = filament_solaris_trans('languages');

        if (is_array($translations) && isset($translations[$locale])) {
            return $translations[$locale];
        }

        if (class_exists(Locale::class) && function_exists('locale_get_display_language')) {
            $name = Locale::getDisplayLanguage($locale, $inLocale ?? app()->getLocale());

            if ($name && $name !== $locale) {
                return ucfirst($name);
            }
        }

        return $locale;
    }

    /**
     * Get the raw locales array from the fallback chain.
     *
     * @return array<int|string, string>
     */
    private function resolveRawLocales(): array
    {
        return FilamentSolarisFacade::getLocales()
            ?? $this->resolveConfig('locale.supported')
            ?? config('app.supported_locales')
            ?? [config('app.locale', 'en')];
    }

    /**
     * Check if prompt logging is enabled.
     */
    public function isPromptLoggingEnabled(): bool
    {
        return (bool) $this->resolveConfig('prompt_logging.enabled', false);
    }

    public function getPromptLoggingChannel(): ?string
    {
        return $this->resolveConfig('prompt_logging.channel');
    }

    /**
     * Whether AiGenerateAction logs its failure manifest on a partial-failure run.
     */
    public function isFailureLoggingEnabled(): bool
    {
        return (bool) $this->resolveConfig('failure_logging.enabled', true);
    }

    public function getFailureLoggingChannel(): ?string
    {
        return $this->resolveConfig('failure_logging.channel');
    }

    public function isBatchTrackingEnabled(): bool
    {
        return (bool) $this->resolveConfig('batch_tracking.enabled', false);
    }

    public function getBatchRunsTable(): string
    {
        return (string) $this->resolveConfig('batch_tracking.database.tables.runs', 'solaris_batch_runs');
    }

    public function getBatchProblemsTable(): string
    {
        return (string) $this->resolveConfig('batch_tracking.database.tables.problems', 'solaris_batch_problems');
    }

    public function getBatchResultsTable(): string
    {
        return (string) $this->resolveConfig('batch_tracking.database.tables.results', 'solaris_batch_results');
    }

    public function getBatchStagedRecordsTable(): string
    {
        return (string) $this->resolveConfig('batch_tracking.database.tables.staged_records', 'solaris_staged_records');
    }

    public function getResultsSummaryLimit(): int
    {
        return (int) $this->resolveConfig('batch_tracking.results.summary_limit', 100);
    }

    /**
     * Get the completion handlers that fire when a batch run finishes.
     *
     * @return array<int, class-string<BatchCompletionHandler>>
     */
    public function getBatchCompletionHandlers(): array
    {
        return (array) $this->resolveConfig('batch_tracking.completion.handlers', [NotifyOnBatchCompletion::class]);
    }

    public function shouldNotifyOnBatchCompletion(): bool
    {
        return (bool) $this->resolveConfig('batch_tracking.completion.notify', true);
    }

    /** Whether a queued staging run tells its user the review is ready (or failed to prepare), spec 60. */
    public function shouldNotifyOnStagedReview(): bool
    {
        return (bool) $this->resolveConfig('batch_tracking.review.notify', true);
    }

    /** The private disk a run's review files are stored on (spec 69). */
    public function getReviewFilesDisk(): string
    {
        return (string) $this->resolveConfig('batch_tracking.review.files.disk', 'local');
    }

    /** The folder on that disk, without surrounding slashes. */
    public function getReviewFilesDirectory(): string
    {
        return trim((string) $this->resolveConfig('batch_tracking.review.files.directory', 'solaris-reviews'), '/');
    }

    public function shouldAttachBatchFailureReport(): bool
    {
        return (bool) $this->resolveConfig('batch_tracking.completion.failure_report', true);
    }

    public function getBatchPruneAfterDays(): ?int
    {
        $days = $this->resolveConfig('batch_tracking.database.pruning.after_days');

        return $days === null ? null : (int) $days;
    }

    /** Idle days after which an abandoned Staged run, or an interrupted one with review files, is pruned; null = never. */
    public function getBatchPruneStagedAfterDays(): ?int
    {
        $days = $this->resolveConfig('batch_tracking.database.pruning.staged_after_days');

        return $days === null ? null : (int) $days;
    }

    public function getBatchPruneChunk(): int
    {
        return (int) $this->resolveConfig('batch_tracking.database.pruning.chunk', 500);
    }

    public function getQueueName(): ?string
    {
        $name = $this->resolveConfig('batch_tracking.queue.name');

        return $name === null ? null : (string) $name;
    }

    public function getQueueConnection(): ?string
    {
        $connection = $this->resolveConfig('batch_tracking.queue.connection');

        return $connection === null ? null : (string) $connection;
    }

    public function getThrottleWindowMinutes(): int
    {
        return (int) $this->resolveConfig('batch_tracking.queue.throttle_window', 1440);
    }

    public function getRetryMaxWaitSeconds(): int
    {
        return (int) $this->resolveConfig('batch_tracking.retries.max_wait', 60);
    }

    public function getBatchLiveUpdatesPollInterval(): string
    {
        return (string) $this->resolveConfig('batch_tracking.live_updates.poll_interval', '3s');
    }

    /**
     * Whether batch progress events should broadcast.
     *
     * Null means "auto" — the caller decides based on broadcasting.default.
     */
    public function shouldBroadcastBatchUpdates(): ?bool
    {
        $broadcast = $this->resolveConfig('batch_tracking.live_updates.broadcast');

        return $broadcast === null ? null : (bool) $broadcast;
    }

    /**
     * Get the default AI provider.
     *
     * @return Lab|array<string, string>|array<int, string>|string|null
     */
    public function getDefaultProvider(): Lab|array|string|null
    {
        return $this->resolveConfig('ai.default_provider');
    }

    /**
     * Get the default AI model.
     */
    public function getDefaultModel(): ?string
    {
        return $this->resolveConfig('ai.default_model');
    }

    /**
     * Get the default timeout in seconds.
     */
    public function getDefaultTimeout(): ?int
    {
        $value = $this->resolveConfig('ai.default_timeout');

        return $value !== null ? (int) $value : null;
    }

    public function getDefaultTemperature(): ?float
    {
        $value = $this->resolveConfig('ai.default_temperature');

        return $value !== null ? (float) $value : null;
    }

    public function getDefaultMaxTokens(): ?int
    {
        $value = $this->resolveConfig('ai.default_max_tokens');

        return $value !== null ? (int) $value : null;
    }

    public function getDefaultMaxSteps(): ?int
    {
        $value = $this->resolveConfig('ai.default_max_steps');

        return $value !== null ? (int) $value : null;
    }

    public function getDefaultTopP(): ?float
    {
        $value = $this->resolveConfig('ai.default_top_p');

        return $value !== null ? (float) $value : null;
    }

    public function getDefaultStrictSchema(): bool
    {
        return (bool) $this->resolveConfig('ai.default_strict_schema');
    }

    /**
     * Get the default transcription provider.
     *
     * @return Lab|array<string, string>|array<int, string>|string|null
     */
    public function getDefaultTranscriptionProvider(): Lab|array|string|null
    {
        return $this->resolveConfig('transcription.default_provider');
    }

    /**
     * Get the default transcription model.
     */
    public function getDefaultTranscriptionModel(): ?string
    {
        return $this->resolveConfig('transcription.default_model');
    }

    /**
     * Get the default transcription timeout in seconds.
     */
    public function getDefaultTranscriptionTimeout(): ?int
    {
        $value = $this->resolveConfig('transcription.default_timeout');

        return $value !== null ? (int) $value : null;
    }

    /**
     * Whether the dictation button is added to every RichEditor's toolbar.
     */
    public function shouldEnableRichEditorToolbarButton(): bool
    {
        return (bool) $this->resolveConfig('transcription.enable_rich_editor_toolbar_btn', false);
    }

    /**
     * Get the default image generation provider.
     *
     * @return Lab|array<string, string>|array<int, string>|string|null
     */
    public function getDefaultImageProvider(): Lab|array|string|null
    {
        return $this->resolveConfig('image_generation.default_provider');
    }

    /**
     * Get the default image generation model.
     */
    public function getDefaultImageModel(): ?string
    {
        return $this->resolveConfig('image_generation.default_model');
    }

    /**
     * Get the default image generation timeout in seconds.
     */
    public function getDefaultImageTimeout(): ?int
    {
        $value = $this->resolveConfig('image_generation.default_timeout');

        return $value !== null ? (int) $value : null;
    }

    /**
     * Get the default image size.
     */
    public function getDefaultImageSize(): ?string
    {
        return $this->resolveConfig('image_generation.default_size');
    }

    /**
     * Get the default image quality.
     */
    public function getDefaultImageQuality(): ?string
    {
        return $this->resolveConfig('image_generation.default_quality');
    }

    /**
     * Get the default image storage disk.
     */
    public function getDefaultImageDisk(): ?string
    {
        return $this->resolveConfig('image_generation.default_disk');
    }

    /**
     * Get the default image storage directory.
     */
    public function getDefaultImageDirectory(): string
    {
        return (string) $this->resolveConfig('image_generation.default_directory', 'ai-images');
    }

    /**
     * Get the default image storage visibility.
     */
    public function getDefaultImageVisibility(): ?string
    {
        return $this->resolveConfig('image_generation.default_visibility');
    }

    /**
     * Get the per-preset overrides for a specific preset class.
     *
     * Merges the current panel's plugin preset entry (if any) on top of the
     * global config entry so an app can supplement, not just replace.
     *
     * @return array{provider: Lab|array|string|null, model: ?string, timeout: ?int, temperature: ?float, max_tokens: ?int, max_steps: ?int, top_p: ?float, strict_schema: ?bool}
     */
    public function getPresetProvider(string $presetClass): array
    {
        $globalEntry = $this->packageConfig('preset_providers', [])[$presetClass] ?? [];
        $pluginEntry = $this->pluginPresetEntry($presetClass);

        $config = array_merge($globalEntry, $pluginEntry);

        return [
            'provider' => $config['provider'] ?? null,
            'model' => $config['model'] ?? null,
            'timeout' => isset($config['timeout']) ? (int) $config['timeout'] : null,
            'temperature' => isset($config['temperature']) ? (float) $config['temperature'] : null,
            'max_tokens' => isset($config['max_tokens']) ? (int) $config['max_tokens'] : null,
            'max_steps' => isset($config['max_steps']) ? (int) $config['max_steps'] : null,
            'top_p' => isset($config['top_p']) ? (float) $config['top_p'] : null,
            'strict_schema' => isset($config['strict_schema']) ? (bool) $config['strict_schema'] : null,
        ];
    }

    /**
     * Look up the current panel plugin's preset entry for a given preset class.
     *
     * @return array<string, mixed>
     */
    private function pluginPresetEntry(string $presetClass): array
    {
        $plugin = FilamentSolarisPlugin::current();

        if ($plugin === null) {
            return [];
        }

        $presetProviders = $plugin->getOverride('preset_providers') ?? [];

        return $presetProviders[$presetClass] ?? [];
    }

    /**
     * Get the resolved factory map combining config and runtime registrations.
     *
     * @return array<class-string, class-string>
     */
    public function getResolvedFactoryMap(): array
    {
        return array_merge(
            $this->getFactoryMap(),
            FilamentSolarisFacade::getRuntimeFactories(),
        );
    }
}
