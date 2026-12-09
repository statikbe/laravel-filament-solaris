<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Support\Metadata\ClosureFieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;

/**
 * The per-field metadata setters an action shares (specs 45 and 61):
 * `fieldMetadata()`, `fieldMetadataInstructions()` and `fieldMetadataBadge()`,
 * resolved with Filament injection.
 */
trait HasFieldMetadata
{
    protected Closure|FieldMetadata|null $fieldMetadata = null;

    protected Closure|string|null $fieldMetadataInstructions = null;

    protected ?Closure $fieldMetadataBadge = null;

    /**
     * Ask the model for metadata beside every field's value. Without an
     * argument: {@see EvidenceMetadata}. Otherwise a closure returning the keys
     * (`fn (JsonSchemaTypeFactory $s) => [...]`) or a reusable FieldMetadata
     * preset (`MyMetadata::make()`). null turns it off.
     *
     * A closure is evaluated on every use with Filament injection (`$livewire`,
     * `$record`, ...) and may also return a FieldMetadata preset or null, so a
     * preset can be picked at runtime.
     */
    public function fieldMetadata(Closure|FieldMetadata|null $metadata = null): static
    {
        $this->fieldMetadata = func_num_args() === 0 ? EvidenceMetadata::make() : $metadata;

        return $this;
    }

    /**
     * Prompt language explaining the metadata keys. Overrides a preset's own
     * instructions(). A closure receives `$userInput` (and, on AiFormAction,
     * `$sourceData` and `$locale`).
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

    public function getFieldMetadataBadge(): ?Closure
    {
        return $this->fieldMetadataBadge;
    }

    /**
     * @param  array<string, mixed>  $injections
     */
    public function getFieldMetadata(array $injections = []): ?FieldMetadata
    {
        if (! $this->fieldMetadata instanceof Closure) {
            return $this->fieldMetadata;
        }

        $resolved = $this->evaluate($this->fieldMetadata, $injections, [JsonSchemaTypeFactory::class => new JsonSchemaTypeFactory]);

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
}
