<?php

namespace Statikbe\FilamentSolaris\Actions;

use Closure;
use Filament\Schemas\Components\Component;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use InvalidArgumentException;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Concerns\HasFormPipeline;
use Statikbe\FilamentSolaris\Concerns\HasPromptPipeline;
use Statikbe\FilamentSolaris\Concerns\HasSourceFields;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Support\Metadata\ClosureFieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\FieldAnnotation;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\MetadataBadgeRenderer;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;

class AiFormAction extends SolarisAction
{
    use HasFormPipeline;
    use HasPromptPipeline;
    use HasSourceFields;

    /** @var bool|array<int, string> */
    protected bool|array $selectablePreviewFields = false;

    protected Closure|FieldMetadata|null $fieldMetadata = null;

    protected Closure|string|null $fieldMetadataInstructions = null;

    protected ?Closure $fieldMetadataBadge = null;

    protected ?Closure $afterFieldsWritten = null;

    protected bool|Closure $annotateFields = false;

    /**
     * {@inheritDoc}
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->icon(FilamentSolaris::config()->getActionIcon());

        $this->requiresConfirmation(function (AiFormAction $action): bool {
            if ($this->hasPreviewData()) {
                return false;
            }

            return ! empty($action->getFilledTargetFieldLabels());
        });

        $this->modalDescription(function (AiFormAction $action): ?string {
            if ($this->hasPreviewData()) {
                return null;
            }

            $filledLabels = $action->getFilledTargetFieldLabels();

            if (empty($filledLabels)) {
                return null;
            }

            return filament_solaris_trans_choice('notifications.overwrite_warning', count($filledLabels), [
                'fields' => $this->formatFieldList($filledLabels),
            ]);
        });

        $this->schema(function (AiFormAction $action): array {
            if ($this->hasPreviewData()) {
                return [];
            }

            return $action->getUserInputFormSchema();
        });

        $this->action(function (AiFormAction $action, array $data = []) {
            $action->execute($data);
        });
    }

    /**
     * Execute the AI action pipeline.
     *
     * @param  array<string, mixed>  $data  Modal form data (user input)
     */
    public function execute(array $data = []): void
    {
        if ($this->hasPreviewData()) {
            $this->halt();

            return;
        }

        $this->validateConfiguration();
        $this->validatePreviewConfiguration();

        $userInput = $data;
        $sourceData = $this->getSourceFieldValues();

        if ($this->warnIfSourceFieldsEmpty($sourceData)) {
            return;
        }

        $this->runPipeline($sourceData, $userInput);
    }

    /**
     * Include source fields in schema resolution lookup.
     *
     * @return array<string>
     */
    protected function getFieldNamesForSchemaResolution(): array
    {
        return array_merge($this->getSourceFields(), $this->getTargetFields());
    }

    /**
     * Let the user tick which fields the preview writes. Implies the preview.
     * `true` makes every target field selectable; an array limits selection to
     * those fields (the rest are always written); `false` turns selection off
     * and leaves the preview as configured.
     *
     * @param  bool|array<int, string>  $fields
     */
    public function withSelectablePreview(bool|array $fields = true): static
    {
        $this->selectablePreviewFields = $fields;

        if ($fields !== false) {
            $this->withPreview();
        }

        return $this;
    }

    /**
     * @return array<int, string>|null null when selection is off
     */
    public function getSelectablePreviewFields(): ?array
    {
        return match (true) {
            $this->selectablePreviewFields === false => null,
            $this->selectablePreviewFields === true => $this->getTargetFields(),
            default => array_values($this->selectablePreviewFields),
        };
    }

    /**
     * Ask the model for metadata beside every target field's value: a closure
     * returning the keys (`fn (JsonSchemaTypeFactory $s) => [...]`) or a
     * reusable FieldMetadata preset (`MyMetadata::make()`). null turns it off.
     *
     * A closure is evaluated on every use with Filament injection (`$livewire`,
     * `$record`, ...) and may also return a FieldMetadata preset or null, so a
     * preset can be picked at runtime.
     */
    public function fieldMetadata(Closure|FieldMetadata|null $metadata): static
    {
        $this->fieldMetadata = $metadata;

        return $this;
    }

    /**
     * Prompt language explaining the metadata keys. Overrides a preset's own
     * instructions(). A closure receives `$sourceData`, `$userInput` and `$locale`.
     */
    public function fieldMetadataInstructions(Closure|string|null $instructions): static
    {
        $this->fieldMetadataInstructions = $instructions;

        return $this;
    }

    /**
     * The badge shown beside each field in the preview. Overrides the
     * metadata's own badge(). Receives `$metadata` (that field's metadata),
     * `$fieldName` and `$value` (the previewed value); returns a schema
     * Component, or null for no badge.
     */
    public function fieldMetadataBadge(?Closure $badge): static
    {
        $this->fieldMetadataBadge = $badge;

        return $this;
    }

    /**
     * Called after fields are written to the form — on the direct path and on
     * preview Accept — with `$values` (what was written) and `$metadata`
     * (keyed by field; [] when metadata is off). Not called when nothing is written.
     */
    public function afterFieldsWritten(?Closure $callback): static
    {
        $this->afterFieldsWritten = $callback;

        return $this;
    }

    /**
     * Annotate every written field with its metadata's annotation: a hint
     * beside the field that stays until the field is edited. Needs
     * fieldMetadata() and the InteractsWithSolarisPreview host trait.
     *
     * A closure overrides the metadata's own annotation(): it receives
     * `$metadata` (that field's metadata), `$fieldName` and `$value` (the
     * written value) and returns a FieldAnnotation, or null for none.
     * `false` turns annotations off (the default).
     */
    public function annotateFields(bool|Closure $annotate = true): static
    {
        $this->annotateFields = $annotate;

        return $this;
    }

    public function shouldAnnotateFields(): bool
    {
        return $this->annotateFields !== false;
    }

    public function getFieldMetadata(): ?FieldMetadata
    {
        if (! $this->fieldMetadata instanceof Closure) {
            return $this->fieldMetadata;
        }

        $resolved = $this->evaluate($this->fieldMetadata, [], [JsonSchemaTypeFactory::class => new JsonSchemaTypeFactory]);

        return match (true) {
            is_array($resolved) => new ClosureFieldMetadata(fn () => $resolved),
            $resolved instanceof FieldMetadata, $resolved === null => $resolved,
            default => throw new InvalidArgumentException('fieldMetadata() closure must return an array of keys, a FieldMetadata or null; got '.get_debug_type($resolved).'.'),
        };
    }

    /**
     * @param  array<string, mixed>  $injections
     */
    public function getFieldMetadataInstructions(array $injections = []): ?string
    {
        $instructions = $this->fieldMetadataInstructions instanceof Closure
            ? $this->evaluate($this->fieldMetadataInstructions, $injections)
            : $this->fieldMetadataInstructions;

        return $instructions === null ? null : (string) $instructions;
    }

    /**
     * {@inheritDoc}
     *
     * Resolves the metadata once per render: if a fieldMetadata() closure now
     * returns something else (or null), fields whose stored metadata matches
     * no case simply get no badge.
     *
     * @throws InvalidArgumentException when a badge closure returns a non-Component
     */
    public function getPreviewBadges(array $previewData): array
    {
        $fieldMetadata = $this->fieldMetadataBadge === null ? $this->getFieldMetadata() : null;
        $livewire = $this->getLivewire();
        $badges = [];

        foreach ($previewData['metadata'] ?? [] as $fieldName => $metadata) {
            if (empty($metadata)) {
                continue;
            }

            $badge = $this->fieldMetadataBadge !== null
                ? $this->evaluate($this->fieldMetadataBadge, [
                    'metadata' => $metadata,
                    'fieldName' => $fieldName,
                    'value' => $previewData['values'][$fieldName] ?? null,
                ])
                : $fieldMetadata?->badge($metadata);

            if ($badge === null) {
                continue;
            }

            if (! $badge instanceof Component) {
                throw new InvalidArgumentException(sprintf(
                    'fieldMetadataBadge() must return a %s or null for field "%s"; got %s.',
                    Component::class,
                    $fieldName,
                    get_debug_type($badge),
                ));
            }

            $badges[$fieldName] = MetadataBadgeRenderer::render($badge, $livewire);
        }

        return $badges;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, mixed>>  $metadata
     */
    protected function callAfterFieldsWritten(array $values, array $metadata): void
    {
        if ($this->afterFieldsWritten === null) {
            return;
        }

        $this->evaluate($this->afterFieldsWritten, ['values' => $values, 'metadata' => $metadata]);
    }

    /**
     * Store the annotation of every written field on the host, keyed by the
     * field's absolute state path. Replaces this action's earlier entries for
     * all its target fields, so a failed, deselected or unannotated field
     * keeps no stale entry; other fields' entries are untouched.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, mixed>>  $metadata
     *
     * @throws InvalidArgumentException when an annotateFields() closure returns a non-FieldAnnotation
     */
    protected function storeFieldAnnotations(Component $schemaComponent, array $values, array $metadata): void
    {
        if (! $this->shouldAnnotateFields()) {
            return;
        }

        $livewire = $this->getLivewire();
        $annotations = $livewire->solarisFieldAnnotations;
        $schemaName = $schemaComponent->getRootContainer()->getKey();
        $fieldMetadata = $this->annotateFields instanceof Closure ? null : $this->getFieldMetadata();

        foreach ($this->getTargetFields() as $fieldName) {
            $path = $schemaComponent->resolveRelativeStatePath($fieldName);

            unset($annotations[$path]);

            if (! array_key_exists($fieldName, $values)) {
                continue;
            }

            $annotation = $this->annotateFields instanceof Closure
                ? $this->evaluate($this->annotateFields, [
                    'metadata' => $metadata[$fieldName] ?? [],
                    'fieldName' => $fieldName,
                    'value' => $values[$fieldName],
                ])
                : $fieldMetadata?->annotation($metadata[$fieldName] ?? []);

            if ($annotation === null) {
                continue;
            }

            if (! $annotation instanceof FieldAnnotation) {
                throw new InvalidArgumentException(sprintf(
                    'annotateFields() must return a %s or null for field "%s"; got %s.',
                    FieldAnnotation::class,
                    $fieldName,
                    get_debug_type($annotation),
                ));
            }

            // Store the state as Livewire holds it after `$set` ran Filament's
            // state casts (int option key -> "2", "5" -> 5.0, ...), so the
            // render check compares like with like.
            $annotations[$path] = [
                'schema' => $schemaName,
                'annotation' => $annotation->toArray(),
                'value' => data_get($livewire, $path),
            ];
        }

        $livewire->solarisFieldAnnotations = $annotations;
    }

    protected function requiresHostTrait(): bool
    {
        return $this->shouldAnnotateFields();
    }

    /**
     * Validate the action configuration before execution.
     *
     * @throws \RuntimeException
     */
    private function validateConfiguration(): void
    {
        if (empty($this->getTargetFields())) {
            throw new \RuntimeException('AiFormAction requires at least one target field.');
        }

        if (! $this->hasPromptBuilder()) {
            throw new \RuntimeException('AiFormAction requires a prompt, preset, or custom promptBuilder.');
        }

        // Fail before any AI call on a reserved key.
        $fieldMetadata = $this->getFieldMetadata();
        $fieldMetadata?->resolveKeys(new JsonSchemaTypeFactory);

        if ($this->shouldAnnotateFields() && $fieldMetadata === null) {
            throw new InvalidArgumentException('AiFormAction ->annotateFields() needs ->fieldMetadata(): annotations are built from each field\'s metadata.');
        }

        $selectable = $this->getSelectablePreviewFields();

        if ($selectable === []) {
            throw new \RuntimeException('AiFormAction ->withSelectablePreview() needs at least one field: pass true for every target field, or false to turn selection off.');
        }

        $unknown = array_diff($selectable ?? [], $this->getTargetFields());

        if ($unknown !== []) {
            throw new \RuntimeException(sprintf(
                'AiFormAction ->withSelectablePreview() lists fields that are not target fields: %s.',
                implode(', ', $unknown),
            ));
        }
    }

    // ──────────────────────────────────────────────────────────────
    //  Testing
    // ──────────────────────────────────────────────────────────────

    /**
     * Activate the fake for testing.
     *
     * @param  array<string, mixed>  $response
     */
    public static function fake(array $response = []): AiFormActionFake
    {
        return AiFormActionFake::activate($response);
    }

    /**
     * Simulate an API error.
     */
    public static function fakeError(string $message = 'AI service error'): AiFormActionFake
    {
        return AiFormActionFake::activateError($message);
    }

    /**
     * Simulate an API timeout.
     */
    public static function fakeTimeout(): AiFormActionFake
    {
        return AiFormActionFake::activateTimeout();
    }

    /**
     * Simulate partial failure.
     *
     * @param  array<string, mixed|null>  $response
     */
    public static function fakePartial(array $response): AiFormActionFake
    {
        return AiFormActionFake::activatePartial($response);
    }

    /**
     * Assert that an AiFormAction was called.
     */
    public static function assertCalled(): void
    {
        AiFormActionFake::getInstance()->assertCalled();
    }

    /**
     * Assert with a callback on the call data.
     */
    public static function assertCalledWith(Closure $callback): void
    {
        AiFormActionFake::getInstance()->assertCalledWith($callback);
    }

    /**
     * Assert that no AiFormAction was called.
     */
    public static function assertNotCalled(): void
    {
        AiFormActionFake::getInstance()->assertNotCalled();
    }

    /**
     * Assert the number of times an AiFormAction was called.
     */
    public static function assertCalledTimes(int $count): void
    {
        AiFormActionFake::getInstance()->assertCalledTimes($count);
    }

    /**
     * Assert that one of the AiFormAction fake's laravel/ai prompts matches the callback.
     *
     * @param  Closure(AgentPrompt): bool  $callback
     */
    public static function assertPrompted(Closure $callback): void
    {
        AiFormActionFake::getInstance()->assertPrompted($callback);
    }
}
