<?php

namespace Statikbe\FilamentSolaris\Factories;

use Closure;
use Filament\Schemas\Components\Component;
use Laravel\Ai\Files\File;
use Livewire\Component as LivewireComponent;
use Statikbe\FilamentSolaris\Concerns\HasAttachments;
use Statikbe\FilamentSolaris\Concerns\HasSourceFields;
use Statikbe\FilamentSolaris\Contracts\ComponentFactory as ComponentFactoryContract;
use Statikbe\FilamentSolaris\Exceptions\UnsupportedFactoryOperationException;
use Statikbe\FilamentSolaris\Support\TargetFactories;
use Statikbe\FilamentSolaris\Support\WriteResult;

abstract class ComponentFactory implements ComponentFactoryContract
{
    protected ?string $hint = null;

    public function __construct(
        protected Component $component,
        protected ?Closure $scope = null,
    ) {}

    /**
     * Set a behavioral hint that will be appended to the schema description.
     */
    public function hint(?string $hint): static
    {
        $this->hint = $hint;

        return $this;
    }

    /**
     * Build the final description by appending the hint (if set) to the structural description.
     */
    protected function buildDescription(string $structural): string
    {
        if (! $this->hint) {
            return $structural;
        }

        return $structural !== '' ? "{$structural} {$this->hint}" : $this->hint;
    }

    /**
     * Create a new factory instance.
     */
    public static function make(Component $component, ?Closure $scope = null): static
    {
        return new static($component, $scope);
    }

    /**
     * The same factory for this field in another item of its repeater, which can
     * have rules of its own.
     *
     * @internal
     */
    public function forItem(Component $component): static
    {
        $factory = clone $this;
        $factory->component = $component;

        return $factory;
    }

    /**
     * Get the Filament component this factory wraps.
     */
    public function getComponent(): Component
    {
        return $this->component;
    }

    /**
     * Get the optional scope closure.
     */
    public function getScope(): ?Closure
    {
        return $this->scope;
    }

    /**
     * {@inheritDoc}
     *
     * By default, factories do not support file output. Override this method
     * in factories for components that can receive generated files.
     *
     * @throws UnsupportedFactoryOperationException
     */
    public function toFormValueFromFile(
        string $content,
        string $mimeType,
        ?string $disk = null,
        ?string $directory = null,
        ?string $visibility = null,
    ): mixed {
        throw UnsupportedFactoryOperationException::fileOutput(static::class);
    }

    /**
     * Take over what the action set for this field. Called once, before anything else.
     *
     * @internal
     */
    public function configure(TargetFactories $targets, string $path): static
    {
        return $this;
    }

    /**
     * Check, before the AI is asked, that it can fill this field. Returns null
     * when it can, or a message for the user why it can't now. Throw on a setting
     * that can never work.
     *
     * @param  bool  $hasPreview  whether the user sees the answer before it is written
     */
    public function prepare(string $label, bool $hasPreview): ?string
    {
        return null;
    }

    /**
     * What the AI's answer is about, when it changes what the field has: a text
     * for the prompt, and the state to read the answer with. In the preview chat
     * it stays that of the first turn. Null when the answer stands by itself.
     *
     * @internal
     *
     * @return array{prompt: string, state: array<array-key, mixed>}|null
     */
    public function startingPoint(): ?array
    {
        return null;
    }

    /** Whether writing replaces what the field has, so the user is asked first. */
    public function overwrites(): bool
    {
        return true;
    }

    /** Whether this form value leaves the field as it is: then nothing is written and the user is told. */
    public function changesNothing(mixed $formValue): bool
    {
        return false;
    }

    /**
     * The form value with each value in it as `$change` returns it, for the
     * sanitizers. Override it for a value that holds several.
     *
     * @param  Closure(string $path, mixed $value): mixed  $change  path as in `words.text`
     */
    public function mapValues(mixed $formValue, string $path, Closure $change): mixed
    {
        return $change($path, $formValue);
    }

    /**
     * Write the form value. Default: it becomes the state of the field. Override
     * it for a field that is more than one value to set, such as a repeater.
     *
     * @param  mixed  $formValue  what {@see toFormValue()} returned
     * @param  Closure(mixed $state): void  $set  sets the state of the field
     */
    public function writeState(mixed $formValue, Closure $set): WriteResult
    {
        $set($formValue);

        return new WriteResult;
    }

    /**
     * The state of a source field, as the AI reads it. Default: as it is. Override
     * it for a state the AI should not see like that, as a repeater's, which has
     * item keys and every attribute of a record. Keep an empty state empty: the
     * action warns when all source fields are.
     */
    public function toSourceContext(mixed $state): mixed
    {
        return $state;
    }

    /**
     * A state the AI may change, in the form it answers in: the reverse of
     * {@see toFormValue()}. Default: as it is. Not {@see toPromptContext()}, which
     * is for reading and may lose something, as the formatting of a rich text.
     */
    public function toAiValue(mixed $state): mixed
    {
        return $state;
    }

    /**
     * Convert form-state value(s) into laravel/ai attachment objects.
     *
     * Default behaviour returns no attachments — only file-shaped components
     * (FileUpload, SpatieMediaLibraryFileUpload) override this to produce
     * `Files\File` instances. Called statically by `HasAttachments` so the
     * dispatch can pick the right subclass without instantiating a factory.
     *
     * @return array<int, File>
     */
    public static function toAttachments(mixed $value, ?string $disk): array
    {
        return [];
    }

    /**
     * Whether {@see readState()} reads the raw state in `$livewire->data`, not
     * that of the form schema the action is in.
     */
    public static function readsRawState(): bool
    {
        return false;
    }

    /**
     * Read this field's current value from the Livewire component.
     *
     * The default goes through Filament's schema-based `Get` utility when a
     * `$schemaComponent` is provided — that works for every "normal" field
     * (TextInput, Textarea, Select, Toggle, CheckboxList, RichEditor, etc.)
     * and is the same path target reads use. Falls back to `$livewire->data`
     * when no schema is bound (standalone tests, components built without a
     * Filament schema).
     *
     * Factories whose component holds **raw, non-normalised state** override
     * this — most notably `FileUploadFactory`, where the live Livewire shape
     * `[uuid => TemporaryUploadedFile]` doesn't survive `Get`'s normalisation
     * and is what {@see toAttachments()} was designed to interpret.
     *
     * Called by both source-field collection ({@see HasSourceFields})
     * and attachment resolution ({@see HasAttachments})
     * so the asymmetry between text-shaped and file-shaped state lives in one
     * factory override rather than as a special case in either trait.
     */
    public static function readState(
        LivewireComponent $livewire,
        string $field,
        ?Component $schemaComponent = null,
    ): mixed {
        if ($schemaComponent !== null) {
            return $schemaComponent->makeGetUtility()($field);
        }

        return data_get($livewire->data ?? [], $field);
    }

    /**
     * {@inheritDoc}
     */
    public function toPreviewDisplay(mixed $formValue): array
    {
        return [
            'display' => (string) $this->toPromptContext($formValue),
            'type' => 'text',
        ];
    }

    /**
     * {@inheritDoc}
     *
     * No-op by default. JS-driven widgets (FilePond, TipTap, code editors, …)
     * override this to push a browser-side update via `$livewire->js()`.
     */
    public function afterStateHydration(mixed $formValue, LivewireComponent $livewire): void
    {
        // Intentionally empty.
    }
}
