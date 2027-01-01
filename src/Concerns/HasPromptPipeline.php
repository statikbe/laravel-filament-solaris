<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Providers\Tools\ProviderTool;
use LogicException;
use RuntimeException;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Contracts\PromptBuilder;
use Statikbe\FilamentSolaris\Contracts\WritesFieldState;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Factories\ComponentFactory;
use Statikbe\FilamentSolaris\Factories\RepeaterFactory;
use Statikbe\FilamentSolaris\Factories\SchemaFactory;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Prompts\InlinePromptBuilder;
use Statikbe\FilamentSolaris\Prompts\Presets\Preset;
use Statikbe\FilamentSolaris\Prompts\ViewPromptBuilder;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Support\FactorySchema;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;
use Statikbe\FilamentSolaris\Support\PreviewSelection;
use Statikbe\FilamentSolaris\Support\SolarisNotification;

/**
 * Text-generation pipeline plumbing for Solaris actions.
 *
 * Owns the bits that are specific to running a structured-response AI call:
 * PromptBuilder/Preset selection, locale, text-generation options
 * (temperature/maxTokens/maxSteps/topP/tools), preset-aware provider+timeout
 * resolution, factory-driven result transformation, conversational refinement.
 *
 * Form-side helpers (resolveFieldLabel, resolveFormSchemaComponent, etc.) come
 * from {@see HasFormPipeline}. Provider/timeout state, withPreview, and
 * executeAiCall come from {@see SolarisAction}.
 */
trait HasPromptPipeline
{
    use HasDefaultUserInput, HasUserInput {
        HasDefaultUserInput::getDefaultUserInputFromBuilder insteadof HasUserInput;
    }
    use HasGenerationOptions;
    use HasTargetFields;

    /** @var array<string, ComponentFactory>|null the checked targets, for the prompt that follows */
    private ?array $preparedFactories = null;

    private bool $answeredWithoutItems = false;

    protected ?PromptBuilder $promptBuilder = null;

    protected string|View|Closure|null $promptInstruction = null;

    protected string|Closure|null $localeOverride = null;

    /** @var array<Tool|ProviderTool>|Closure|null */
    protected array|Closure|null $pipelineTools = null;

    /**
     * Per-action sanitizer applied to every AI value before it's written to
     * form state. Receives the value returned by the factory's
     * {@see ComponentFactory::toFormValue()}; whatever it returns replaces
     * that value. Default: not set (identity).
     */
    /** @var Closure|Sanitizer|array<int, Closure|Sanitizer>|null */
    protected Closure|Sanitizer|array|null $sanitizer = null;

    /**
     * Per-field sanitizers, keyed by field name. Override the per-action
     * {@see $sanitizer} for that specific field.
     *
     * @var array<string, Closure|Sanitizer|array<int, Closure|Sanitizer>>
     */
    protected array $fieldSanitizers = [];

    /**
     * Set an inline prompt instruction or a Blade view.
     */
    public function prompt(string|View|Closure $instruction): static
    {
        // A closure's return type isn't known until it's evaluated, so builder
        // selection for the closure case is deferred to buildPrompt().
        $this->promptBuilder = $instruction instanceof Closure
            ? null
            : $this->resolvePromptBuilderFor($instruction);

        $this->promptInstruction = $instruction;

        return $this;
    }

    /**
     * Select the prompt builder for a resolved instruction: a Blade view uses
     * the view builder, a string the inline builder.
     */
    private function resolvePromptBuilderFor(string|View $instruction): PromptBuilder
    {
        return $instruction instanceof View
            ? new ViewPromptBuilder
            : new InlinePromptBuilder;
    }

    /**
     * Set a Preset as the PromptBuilder.
     */
    public function preset(Preset $preset): static
    {
        $this->promptBuilder = $preset;

        return $this;
    }

    /**
     * Set a custom PromptBuilder instance directly.
     */
    public function promptBuilder(PromptBuilder $builder): static
    {
        $this->promptBuilder = $builder;

        return $this;
    }

    /**
     * Override the locale for this action.
     */
    public function locale(string|Closure $locale): static
    {
        $this->localeOverride = $locale;

        return $this;
    }

    /**
     * Resolve the locale for this action.
     */
    public function getLocale(): string
    {
        return $this->evaluate($this->localeOverride) ?? app()->getLocale();
    }

    /**
     * Set the tools available to the agent for this action.
     *
     * @param  array<Tool|ProviderTool>|Closure  $tools
     */
    public function tools(array|Closure $tools): static
    {
        $this->pipelineTools = $tools;

        return $this;
    }

    /**
     * Sanitize every AI value before it's written to form state.
     *
     * The closure receives the value returned by the factory's
     * `toFormValue()` and must return the sanitized value. Applied to
     * every target field unless overridden per-field via
     * {@see sanitizeField()}.
     *
     * Use this when the form is public-facing or AI-populated values
     * may later be rendered as raw HTML, included in emails, etc. — see
     * the "Security Considerations" section in the README.
     *
     * Example with HTML Purifier:
     *
     * ```php
     * AiFormAction::make('summarize')
     *     ->targetField('summary')
     *     ->sanitize(fn (string $value) => \Mews\Purifier\Facades\Purifier::clean($value));
     * ```
     *
     * @param  Closure(string): string|Sanitizer|array<int, Closure|Sanitizer>  $sanitizer
     */
    public function sanitize(Closure|Sanitizer|array $sanitizer): static
    {
        $this->sanitizer = $sanitizer;

        return $this;
    }

    /**
     * Sanitize a single target field's AI value.
     *
     * Overrides any per-action {@see sanitize()} closure for this field
     * only. Use when different target fields need different sanitization
     * (e.g. `summary` stripped to plain text, `body_html` passed through
     * an HTML purifier).
     *
     * @param  Closure(string): string|Sanitizer|array<int, Closure|Sanitizer>  $sanitizer
     */
    public function sanitizeField(string $field, Closure|Sanitizer|array $sanitizer): static
    {
        $this->fieldSanitizers[$field] = $sanitizer;

        return $this;
    }

    /**
     * Resolve the timeout for this pipeline call.
     *
     * Resolution chain (highest to lowest priority):
     * 1. Action ->timeout()
     * 2. Config preset_providers[class].timeout
     * 3. Config default_timeout
     * 4. null (laravel/ai default)
     */
    protected function resolveTimeout(): ?int
    {
        $timeout = $this->resolveActionTimeout();

        if ($timeout !== null) {
            return $timeout;
        }

        $config = FilamentSolaris::config();

        if ($this->promptBuilder instanceof Preset) {
            $presetConfig = $config->getPresetProvider(get_class($this->promptBuilder));
            if ($presetConfig['timeout'] !== null) {
                return $presetConfig['timeout'];
            }
        }

        return $config->getDefaultTimeout();
    }

    /**
     * Resolve text-generation options for this pipeline call.
     *
     * Resolution chain per option (highest to lowest priority):
     * 1. Action ->temperature() / ->maxTokens() / ->maxSteps() / ->topP() / ->strictSchema()
     * 2. Preset ->temperature() / ... method
     * 3. Config preset_providers[class].{temperature|max_tokens|max_steps|top_p|strict_schema}
     * 4. Config default_{temperature|max_tokens|max_steps|top_p|strict_schema}
     * 5. null (laravel/ai falls back to its own attribute defaults)
     */
    protected function resolveGenerationOptions(): GenerationOptions
    {
        $config = FilamentSolaris::config();
        $preset = $this->promptBuilder instanceof Preset ? $this->promptBuilder : null;
        $presetConfig = $preset !== null ? $config->getPresetProvider(get_class($preset)) : [];

        $temperature = $this->evaluate($this->temperature)
            ?? $preset?->getTemperature()
            ?? $presetConfig['temperature']
            ?? $config->getDefaultTemperature();

        $maxTokens = $this->evaluate($this->maxTokens)
            ?? $preset?->getMaxTokens()
            ?? $presetConfig['max_tokens']
            ?? $config->getDefaultMaxTokens();

        $maxSteps = $this->evaluate($this->maxSteps)
            ?? $preset?->getMaxSteps()
            ?? $presetConfig['max_steps']
            ?? $config->getDefaultMaxSteps();

        $topP = $this->evaluate($this->topP)
            ?? $preset?->getTopP()
            ?? $presetConfig['top_p']
            ?? $config->getDefaultTopP();

        return new GenerationOptions(
            temperature: $temperature !== null ? (float) $temperature : null,
            maxTokens: $maxTokens,
            maxSteps: $maxSteps,
            topP: $topP !== null ? (float) $topP : null,
            strictSchema: $this->evaluate($this->strictSchema)
                ?? $preset?->getStrictSchema()
                ?? $presetConfig['strict_schema']
                ?? $config->getDefaultStrictSchema(),
            providerOptions: $this->evaluate($this->providerOptions) ?? [],
        );
    }

    /**
     * Resolve the provider and model for this pipeline call.
     *
     * Resolution chain (highest to lowest priority):
     * 1. Action ->provider()
     * 2. Preset ->provider()
     * 3. Config preset_providers[class]
     * 4. Config default_provider / default_model
     * 5. null (laravel/ai uses its own defaults)
     *
     * @return array{provider: Lab|array|string|null, model: ?string}
     */
    protected function resolveProviderAndModel(): array
    {
        // 1. Action-level override
        $action = $this->resolveActionProvider();
        if ($action !== null) {
            return $action;
        }

        $config = FilamentSolaris::config();

        // 2. Preset-level override
        if ($this->promptBuilder instanceof Preset) {
            $presetProvider = $this->promptBuilder->getProvider();
            if ($presetProvider !== null) {
                return [
                    'provider' => $presetProvider,
                    'model' => $this->promptBuilder->getModel(),
                ];
            }

            // 3. Config preset_providers
            $presetConfig = $config->getPresetProvider(get_class($this->promptBuilder));
            if ($presetConfig['provider'] !== null) {
                return $presetConfig;
            }
        }

        // 4. Config default_provider / default_model
        return [
            'provider' => $config->getDefaultProvider(),
            'model' => $config->getDefaultModel(),
        ];
    }

    /**
     * Check if a PromptBuilder is configured.
     */
    public function hasPromptBuilder(): bool
    {
        // A closure prompt defers builder selection to buildPrompt(), so
        // promptBuilder is still null here — the closure itself counts as
        // "a prompt is configured".
        return $this->promptBuilder !== null
            || $this->promptInstruction instanceof Closure;
    }

    /**
     * Get the field names used to resolve a form schema component.
     *
     * Override this in consuming classes to include additional fields
     * (e.g. source fields in AiFormAction).
     *
     * @return array<string>
     */
    protected function getFieldNamesForSchemaResolution(): array
    {
        return $this->getTargetFields();
    }

    /**
     * Build the prompt and resolve target factories.
     *
     * @param  array<string, mixed>  $sourceData
     * @param  array<string, mixed>  $userInput
     * @return array{string, array<string, ComponentFactory>}
     */
    protected function buildPrompt(array $sourceData, array $userInput): array
    {
        $factories = $this->preparedFactories ?? $this->resolveTargetFactories();
        $this->preparedFactories = null;
        $record = $this->resolveRecord();
        $locale = $this->getLocale();
        $instruction = $this->promptInstruction ?? '';

        if ($instruction instanceof Closure) {
            $resolved = $this->evaluate($instruction, [
                'sourceData' => $sourceData,
                'userInput' => $userInput,
                'locale' => $locale,
            ]);

            $instruction = $resolved instanceof View ? $resolved : (string) $resolved;

            // Builder wasn't chosen at set-time for a closure — pick it now
            // from the resolved instruction's type.
            $this->promptBuilder ??= $this->resolvePromptBuilderFor($instruction);
        }

        $prompt = $this->promptBuilder->build(
            $instruction,
            $sourceData,
            $factories,
            $record,
            $locale,
            $userInput,
        );

        $metadata = $this->getFieldMetadata();

        if ($metadata !== null) {
            $prompt .= "\n\n".$metadata->promptFragment($this->getFieldMetadataInstructions([
                'sourceData' => $sourceData,
                'userInput' => $userInput,
                'locale' => $locale,
            ]));
        }

        return [$prompt, $factories];
    }

    /**
     * Run the AI pipeline with the given source data and user input: one
     * structured call through {@see AiGenerator}, results applied to the form
     * (or stored for the preview).
     *
     * @param  array<string, mixed>  $sourceData
     * @param  array<string, mixed>  $userInput
     */
    protected function runPipeline(array $sourceData, array $userInput): void
    {
        if (! $this->prepareTargets()) {
            return;
        }

        [$prompt, $factories] = $this->buildPrompt($sourceData, $userInput);

        // Set here, not inside buildPipelineGenerator(), so an override of that
        // method still carries the source data with the call.
        $generator = $this->buildPipelineGenerator($prompt, $factories, $sourceData, $userInput)
            ->callDetails($userInput, $sourceData);

        try {
            $result = $generator->runInline();
        } catch (AiException $e) {
            // The generator already fired SolarisResponseFailed.
            SolarisNotification::sendAiErrorNotification($e, $this->getName());

            return;
        }

        if (! $result instanceof GenerationResult) {
            throw new LogicException('The pipeline generator must return a GenerationResult from a single call, got '.get_debug_type($result).'.');
        }

        $this->applyResults($result->data, $factories, [
            'sourceData' => $sourceData,
            'userInput' => $userInput,
            'conversationId' => $result->conversationId,
        ]);
    }

    /**
     * Build the single-call generator for this pipeline run, configured with
     * the action's own resolved provider, model, timeout and options. Override
     * to customise the generator; the test fakes answer the call through
     * laravel/ai, so an override needn't handle them.
     *
     * @param  array<string, ComponentFactory>  $factories
     * @param  array<string, mixed>  $sourceData
     * @param  array<string, mixed>  $userInput
     */
    protected function buildPipelineGenerator(string $prompt, array $factories, array $sourceData, array $userInput): AiGenerator
    {
        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();
        $timeout = $this->resolveTimeout();
        $options = $this->resolveGenerationOptions();
        $metadata = $this->getFieldMetadata();
        $schema = FactorySchema::resolver($factories);

        $generator = AiGenerator::make()
            ->prompt($prompt)
            ->schema($metadata === null ? $schema : $metadata->wrap($schema))
            ->provider($provider, $model)
            ->timeout($timeout)
            ->options($options)
            ->attachments($this->resolveAttachments($userInput))
            ->eventSource($this->getName(), static::class)
            ->forLivewire($this->getLivewire())
            ->forUser(auth()->user())
            ->conversational($this->isConversational());

        $tools = $this->resolvePipelineTools();

        if ($tools !== null) {
            $generator->tools($tools);
        }

        return $generator;
    }

    /**
     * Apply AI results to the form, or store for preview.
     *
     * @param  array<string, mixed>  $aiResponse
     * @param  array<string, ComponentFactory>  $factories
     * @param  array{sourceData?: array<string, mixed>, userInput?: array<string, mixed>, conversationId?: ?string}  $conversationalContext
     */
    protected function applyResults(
        array $aiResponse,
        array $factories,
        array $conversationalContext = [],
    ): void {
        $result = $this->transformResponse($aiResponse, $factories);

        if ($this->shouldPreview() && ! empty($result['values'])) {
            $this->storePreviewData($result, $factories, $aiResponse, $conversationalContext);
            $this->halt();

            return; // halt() throws, but return for clarity
        }

        $this->writeResults($result['values'], $result['filledLabels'], $result['failedLabels'], $result['metadata']);
    }

    /**
     * The action's tools, evaluated; null when none are set.
     *
     * @return ?iterable<Tool|ProviderTool>
     */
    protected function resolvePipelineTools(): ?iterable
    {
        return $this->pipelineTools !== null ? $this->evaluate($this->pipelineTools) : null;
    }

    /**
     * Unwrap metadata envelopes (when on), then transform values as usual.
     * Metadata survives only for fields that ended up filled.
     *
     * @param  array<string, mixed>  $aiResponse
     * @param  array<string, ComponentFactory>  $factories
     * @return array{values: array<string, mixed>, filledLabels: array<string>, failedLabels: array<string>, metadata: array<string, array<string, mixed>>}
     */
    protected function transformResponse(array $aiResponse, array $factories): array
    {
        $metadata = $this->getFieldMetadata();

        if ($metadata === null) {
            return [...$this->transformResults($aiResponse, $factories), 'metadata' => []];
        }

        $unwrapped = $metadata->unwrap($aiResponse, array_keys($factories));
        $result = $this->transformResults($unwrapped->values, $factories);

        return [...$result, 'metadata' => array_intersect_key($unwrapped->metadata, $result['values'])];
    }

    /**
     * Transform AI response values into form-ready values.
     *
     * @param  array<string, mixed>  $aiResponse
     * @param  array<string, ComponentFactory>  $factories
     * @return array{values: array<string, mixed>, filledLabels: array<string>, failedLabels: array<string>}
     */
    protected function transformResults(array $aiResponse, array $factories): array
    {
        $values = [];
        $filledLabels = [];
        $failedLabels = [];

        foreach ($factories as $fieldName => $factory) {
            if (! array_key_exists($fieldName, $aiResponse)) {
                $failedLabels[] = $this->resolveFieldLabel($fieldName);

                continue;
            }

            $aiValue = $aiResponse[$fieldName];

            if ($aiValue === null) {
                $failedLabels[] = $this->resolveFieldLabel($fieldName);

                continue;
            }

            try {
                $formValue = $factory->toFormValue($aiValue);

                // Nothing to add is no reason to empty the list.
                if ($factory instanceof RepeaterFactory && $formValue === []) {
                    $failedLabels[] = $this->resolveFieldLabel($fieldName);
                    $this->answeredWithoutItems = true;

                    continue;
                }

                $values[$fieldName] = $this->sanitizeFormValue($factory, $fieldName, $formValue);
                $filledLabels[] = $this->resolveFieldLabel($fieldName);
            } catch (\Throwable $e) {
                // Route via report() so the app's exception tracker
                // (Sentry, Bugsnag, Flare, …) picks it up — info-level
                // logs are silently dropped by most production setups.
                report($e);
                $failedLabels[] = $this->resolveFieldLabel($fieldName);
            }
        }

        return compact('values', 'filledLabels', 'failedLabels');
    }

    /**
     * Apply the per-field or per-action sanitizer (if any) to a form value.
     *
     * Field-level closures registered via {@see sanitizeField()} take
     * precedence over the action-level {@see sanitize()} closure.
     */
    protected function applySanitizer(string $fieldName, mixed $formValue): mixed
    {
        $sanitizers = $this->fieldSanitizers;

        // A field of a repeater's items without its own takes that of the repeater.
        for ($path = $fieldName; ! isset($sanitizers[$path]) && str_contains($path, '.');) {
            $path = Str::beforeLast($path, '.');
        }

        return SanitizerExecutor::make($sanitizers[$path] ?? $this->sanitizer)
            ->execute([$fieldName => $formValue])[$fieldName];
    }

    /**
     * The value of a repeater holds those of its items' fields, each with its
     * own sanitizer by path (`words.text`), else the nearest one above it. A
     * {@see SchemaFactory} value can be a structure of any kind: every string in it.
     */
    private function sanitizeFormValue(ComponentFactory $factory, string $path, mixed $formValue): mixed
    {
        if ($factory instanceof RepeaterFactory) {
            return $factory->mapValues($formValue, fn (string $path, mixed $value, ComponentFactory $factory): mixed => $this->sanitizeFormValue($factory, $path, $value));
        }

        if ($factory instanceof SchemaFactory && is_array($formValue)) {
            array_walk_recursive($formValue, function (mixed &$value) use ($path): void {
                $value = $this->applySanitizer($path, $value);
            });

            return $formValue;
        }

        return $this->applySanitizer($path, $formValue);
    }

    /**
     * Write transformed values to form fields and send notifications.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string>  $filledLabels
     * @param  array<string>  $failedLabels
     * @param  array<string, array<string, mixed>>  $metadata
     */
    protected function writeResults(array $values, array $filledLabels, array $failedLabels, array $metadata = []): void
    {
        $schemaComponent = $this->resolveFormSchemaComponent();

        if ($schemaComponent === null) {
            throw new RuntimeException('Could not resolve a form schema component. Ensure the action is attached to a form field or the Livewire component has a "form" schema.');
        }

        // Also finds a field nested in a Section or Grid next to the action's component.
        $set = $schemaComponent->makeSetUtility()->skipComponentsChildSchemasWhileSearching(false);

        // Made now, not when the AI answered: a preview may have been open for a while.
        $factories = $values === [] ? [] : $this->resolveTargetFactories();

        foreach ($values as $fieldName => $formValue) {
            $factory = $factories[$fieldName] ?? null;

            if ($factory instanceof WritesFieldState) {
                $factory->writeState($formValue, $this->getLivewire());
            } else {
                $set($fieldName, $formValue);
            }
        }

        $this->storeFieldAnnotations($schemaComponent, $values, $metadata);

        if ($values !== []) {
            $this->callAfterFieldsWritten($values, $metadata);
        }

        if ($values === [] && $this->answeredWithoutItems && count($failedLabels) === 1) {
            SolarisNotification::sendNothingFound();
        } else {
            $this->sendResultNotifications($filledLabels, $failedLabels);
        }

        foreach ($factories as $fieldName => $factory) {
            if ($factory instanceof RepeaterFactory && $factory->itemsThatDidNotFit() > 0) {
                SolarisNotification::sendItemsDidNotFit($this->resolveFieldLabel($fieldName), $factory->itemsThatDidNotFit());
            }
        }
    }

    /**
     * Accept the preview and apply values to the form — only the ticked fields
     * (plus fixed ones) when selection is on.
     *
     * Called by InteractsWithSolarisPreview when the user clicks "Accept".
     *
     * @param  array<string, mixed>  $data  The preview data stored on the Livewire component
     */
    public function acceptPreview(array $data): void
    {
        // Selectable fields come from the action's own config, never from
        // $data: the client can rewrite solarisPreviewData before accepting.
        $selectable = $this->getSelectablePreviewFields();

        // Same reason: only target fields may be written, whatever the client sent.
        $targetValues = array_intersect_key($data['values'] ?? [], array_flip($this->getTargetFields()));
        $metadata = $data['metadata'] ?? [];

        if ($selectable === null) {
            $this->writeResults($targetValues, $data['filledLabels'], $data['failedLabels'], array_intersect_key($metadata, $targetValues));

            return;
        }

        $values = PreviewSelection::filter($targetValues, $selectable, $data['selected'] ?? []);

        // The user deselected everything: write nothing, say nothing. An empty
        // result (a refinement that filled no field) still falls through so the
        // failure notification is sent, as without selection.
        if ($values === [] && $targetValues !== []) {
            return;
        }

        // A deselected field is not a failure: filled labels come from what is
        // actually written; failedLabels stays as the AI call left it.
        $filledLabels = array_map(
            fn (string $fieldName): string => $this->resolveFieldLabel($fieldName),
            array_keys($values),
        );

        $this->writeResults($values, $filledLabels, $data['failedLabels'], array_intersect_key($metadata, $values));
    }

    /**
     * Send appropriate notification based on filled/failed fields.
     *
     * @param  array<string>  $filledLabels
     * @param  array<string>  $failedLabels
     */
    protected function sendResultNotifications(array $filledLabels, array $failedLabels): void
    {
        SolarisNotification::sendResultNotifications($filledLabels, $failedLabels);
    }

    /**
     * The fields the user can tick in the preview, or null when selection is
     * off. AiFormAction overrides this; other users of the pipeline have none.
     *
     * @return array<int, string>|null
     */
    protected function getSelectablePreviewFields(): ?array
    {
        return null;
    }

    /**
     * The per-field metadata to request, or null when off. AiFormAction
     * overrides this; other users of the pipeline have none.
     */
    protected function getFieldMetadata(): ?FieldMetadata
    {
        return null;
    }

    /**
     * Action-level metadata instructions that override the preset's own.
     *
     * @param  array<string, mixed>  $injections
     */
    protected function getFieldMetadataInstructions(array $injections = []): ?string
    {
        return null;
    }

    /**
     * Hook after fields were written. AiFormAction overrides this.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, mixed>>  $metadata
     */
    protected function callAfterFieldsWritten(array $values, array $metadata): void {}

    /**
     * Hook after fields were written: store their annotations on the host.
     * AiFormAction overrides this; other users of the pipeline store none.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, mixed>>  $metadata
     */
    protected function storeFieldAnnotations(Component $schemaComponent, array $values, array $metadata): void {}

    /**
     * Store preview data on the Livewire component for display in the preview modal.
     *
     * @param  array{values: array<string, mixed>, filledLabels: array<string>, failedLabels: array<string>, metadata?: array<string, array<string, mixed>>}  $result
     * @param  array<string, ComponentFactory>  $factories
     * @param  array<string, mixed>  $aiResponse
     * @param  array{sourceData?: array<string, mixed>, userInput?: array<string, mixed>, conversationId?: ?string}  $conversationalContext
     */
    protected function storePreviewData(
        array $result,
        array $factories,
        array $aiResponse = [],
        array $conversationalContext = [],
    ): void {
        $livewire = $this->getLivewire();
        $displays = $this->buildDisplays($result['values'], $factories);

        $data = [
            'values' => $result['values'],
            'displays' => $displays,
            'filledLabels' => $result['filledLabels'],
            'failedLabels' => $result['failedLabels'],
            'actionName' => $this->getName(),
        ];

        $selectableFields = $this->getSelectablePreviewFields();

        if ($selectableFields !== null) {
            $data['selectable'] = PreviewSelection::selectable(array_keys($displays), $selectableFields);
        }

        $metadata = $this->getFieldMetadata();

        if ($metadata !== null) {
            $data['metadata'] = $result['metadata'] ?? [];
        }

        if ($this->isConversational()) {
            $data['isConversational'] = true;
            $data['conversationId'] = $conversationalContext['conversationId'] ?? null;
            $data['conversationUser'] = auth()->id();
            $data['sourceData'] = $conversationalContext['sourceData'] ?? [];
            $data['userInput'] = $conversationalContext['userInput'] ?? [];
            $data['messages'] = [
                [
                    'role' => 'assistant',
                    'content' => $aiResponse['_message'] ?? filament_solaris_trans('conversation.initial_message'),
                ],
            ];
        }

        $livewire->solarisPreviewData = $data;
        $livewire->solarisPreviewSelected = isset($data['selectable']) && $metadata !== null
            ? PreviewSelection::seed($data['selectable'], fn (string $f): bool => $metadata->startsSelected($result['metadata'][$f] ?? []))
            : ($data['selectable'] ?? null);
    }

    /**
     * Refine the preview results with a conversational follow-up message.
     *
     * @param  array<string, mixed>  $turnAttachments  Files attached to this turn only,
     *                                                 in Livewire's `[uuid => TemporaryUploadedFile]` shape.
     */
    public function refine(string $message, array $turnAttachments = []): void
    {
        $livewire = $this->getLivewire();
        $previewData = $livewire->solarisPreviewData;

        if ($previewData === null || ! ($previewData['isConversational'] ?? false)) {
            return;
        }

        // Append user message (with attachment metadata for chat display)
        $previewData['messages'][] = [
            'role' => 'user',
            'content' => $message,
            'attachments' => $this->extractAttachmentMetadata($turnAttachments),
        ];
        $livewire->solarisPreviewData = $previewData;

        $this->runRefinement($message, $previewData, $turnAttachments);
    }

    /**
     * Run a refinement turn: continue the preview's conversation through
     * {@see AiGenerator::continueConversation()}, on the same generator as the
     * first call ({@see buildPipelineGenerator()}).
     *
     * @param  array<string, mixed>  $previewData
     * @param  array<string, mixed>  $turnAttachments
     */
    protected function runRefinement(string $message, array $previewData, array $turnAttachments = []): void
    {
        $sourceData = $previewData['sourceData'] ?? [];
        $userInput = $previewData['userInput'] ?? [];

        [$prompt, $factories] = $this->buildPrompt($sourceData, $userInput);

        $generator = $this->buildPipelineGenerator($prompt, $factories, $sourceData, $userInput)
            ->callDetails($userInput, $sourceData);

        // Signed out meanwhile, or someone else signed in: not their conversation to read or add to.
        $isOwner = auth()->id() !== null && auth()->id() === ($previewData['conversationUser'] ?? null);
        $conversationId = $isOwner ? $previewData['conversationId'] ?? null : null;

        try {
            $answer = $generator->continueConversation(
                $conversationId,
                $message,
                [...$generator->getAttachments(), ...$this->resolveTurnAttachments($turnAttachments)],
            );
        } catch (AiException $e) {
            // The generator already fired SolarisResponseFailed.
            SolarisNotification::sendAiErrorNotification($e, $this->getName());

            return;
        }

        // Keep the conversation this turn ran in (a new one when the preview
        // had none), so the next turn continues it.
        $this->getLivewire()->solarisPreviewData = [
            ...$this->getLivewire()->solarisPreviewData,
            'conversationId' => $answer->conversationId ?? $conversationId,
            'conversationUser' => auth()->id(),
        ];

        $result = $this->transformResponse($answer->data, $factories);
        $this->updatePreviewData($result, $factories, $answer->data);
    }

    /**
     * Update the existing preview data with refined results.
     *
     * @param  array{values: array<string, mixed>, filledLabels: array<string>, failedLabels: array<string>, metadata?: array<string, array<string, mixed>>}  $result
     * @param  array<string, ComponentFactory>  $factories
     * @param  array<string, mixed>  $aiResponse
     */
    protected function updatePreviewData(array $result, array $factories, array $aiResponse = []): void
    {
        $livewire = $this->getLivewire();
        $previewData = $livewire->solarisPreviewData;
        $previousValues = $previewData['values'] ?? [];
        $metadata = $this->getFieldMetadata();

        $previewData['values'] = $result['values'];
        $previewData['displays'] = $this->buildDisplays($result['values'], $factories);
        $previewData['filledLabels'] = $result['filledLabels'];
        $previewData['failedLabels'] = $result['failedLabels'];

        if (array_key_exists('selectable', $previewData)) {
            $selectable = PreviewSelection::selectable(
                array_keys($previewData['displays']),
                $this->getSelectablePreviewFields() ?? [],
            );

            $livewire->solarisPreviewSelected = $metadata !== null
                ? PreviewSelection::reseedByValue(
                    $livewire->solarisPreviewSelected,
                    $previewData['selectable'],
                    $selectable,
                    $previousValues,
                    $result['values'],
                    fn (string $f): bool => $metadata->startsSelected($result['metadata'][$f] ?? []),
                )
                : PreviewSelection::reseed($livewire->solarisPreviewSelected, $previewData['selectable'], $selectable);
            $previewData['selectable'] = $selectable;
        }

        if ($metadata !== null) {
            $previewData['metadata'] = $result['metadata'] ?? [];
        }

        // Append assistant message
        $previewData['messages'][] = [
            'role' => 'assistant',
            'content' => $aiResponse['_message'] ?? filament_solaris_trans('conversation.refined_message'),
        ];

        $livewire->solarisPreviewData = $previewData;
    }

    /**
     * Resolve the current record, if available.
     */
    protected function resolveRecord(): ?Model
    {
        try {
            $livewire = $this->getLivewire();

            if (method_exists($livewire, 'getRecord')) {
                return $livewire->getRecord();
            }
        } catch (\Throwable) {
            // Not all Livewire components have getRecord()
        }

        return null;
    }

    /**
     * Get labels of target fields that already have values.
     *
     * @return array<string>
     */
    public function getFilledTargetFieldLabels(): array
    {
        $schemaComponent = $this->resolveFormSchemaComponent();

        if ($schemaComponent === null) {
            return [];
        }

        $get = $schemaComponent->makeGetUtility();
        $labels = [];

        foreach ($this->getTargetFields() as $field) {
            if ($this->keepsItems($field)) {
                continue;
            }

            if (filled($get($field))) {
                $labels[] = $this->resolveFieldLabel($field);
            }
        }

        return $labels;
    }

    /** Whether the field is a repeater whose items stay, so there is no overwrite to confirm. */
    private function keepsItems(string $field): bool
    {
        $component = $this->findFormComponent($field);

        if (! $component instanceof Repeater) {
            return false;
        }

        $factory = $this->targetFactories()->make($component, $field);

        return $factory instanceof RepeaterFactory && ! $factory->replacesItems();
    }

    /**
     * Check the targets before the AI is asked, for every action of this
     * pipeline. Returns false when the user was told why nothing can be filled.
     *
     * @throws RuntimeException|InvalidArgumentException for a setting that can't work
     */
    protected function prepareTargets(): bool
    {
        $this->validateTargetPaths();

        $factories = $this->resolveTargetFactories();

        foreach ($factories as $field => $factory) {
            if ($factory instanceof SchemaFactory) {
                // In the AI call, a schema that fails would count as a failed call.
                $factory->responseSchema(new JsonSchemaTypeFactory);
            }

            if ($factory instanceof RepeaterFactory && ! $this->prepareItems($field, $factory)) {
                return false;
            }
        }

        $this->preparedFactories = $factories;

        return true;
    }

    private function prepareItems(string $field, RepeaterFactory $factory): bool
    {
        if (! $factory->hasRoom()) {
            SolarisNotification::sendItemsProblem('items_full', $this->resolveFieldLabel($field));

            return false;
        }

        $factory->ensureFillable();

        if (! $factory->replacesItems()) {
            return true;
        }

        // The user has to see what goes: the records are deleted on save.
        if ($factory->getComponent()->hasRelationship() && ! $this->shouldPreview()) {
            throw new RuntimeException("Replacing the items of [{$field}] deletes their records when the form is saved. Add ->withPreview(), so the user sees which.");
        }

        if (! $factory->getComponent()->isDeletable()) {
            SolarisNotification::sendItemsProblem('items_locked', $this->resolveFieldLabel($field));

            return false;
        }

        return true;
    }
}
