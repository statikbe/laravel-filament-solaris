<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Factories\ComponentFactory;
use Statikbe\FilamentSolaris\Factories\FileUploadFactory;
use Statikbe\FilamentSolaris\Support\ComponentFactoryResolver;
use Statikbe\FilamentSolaris\Support\UploadPathGuard;

trait HasAttachments
{
    /** @var array<string>|Closure */
    protected array|Closure $attachmentFieldList = [];

    /** @var array<string>|Closure */
    protected array|Closure $attachmentUserInputKeyList = [];

    /** @var array<Closure> */
    protected array $attachmentClosures = [];

    /**
     * Bind one or more parent-form FileUpload fields as attachment sources.
     *
     * Accepts a literal field name, an array of field names, or a Closure
     * resolving to either at execution time. Replaces any previously set
     * value — pass an array to bind multiple fields in one call.
     *
     * The field can hold the path of a stored file, and that path comes from
     * the browser. Add Filament's `preventFilePathTampering()` to the field, or
     * a changed request can send any file on the disk.
     */
    public function attachmentField(string|array|Closure $fields): static
    {
        $this->attachmentFieldList = $fields instanceof Closure || is_array($fields)
            ? $fields
            : [$fields];

        return $this;
    }

    /**
     * Bind one or more UserInput modal keys as attachment sources.
     *
     * Accepts a literal key, an array of keys, or a Closure resolving to
     * either at execution time. Replaces any previously set value.
     *
     * An upload field in the modal only accepts uploads; a preset path needs
     * `preventFilePathTampering(allowFilePathUsing: ...)`.
     */
    public function attachmentFromUserInput(string|array|Closure $keys): static
    {
        $this->attachmentUserInputKeyList = $keys instanceof Closure || is_array($keys)
            ? $keys
            : [$keys];

        return $this;
    }

    /**
     * Supply attachments directly.
     *
     * Accepts:
     *   - a single `Files\File` instance (`Image::fromUrl(...)`, `Audio::fromPath(...)`, ...)
     *   - a single Laravel `UploadedFile` (e.g. `$request->file('upload')`) — auto-converted
     *   - an array mixing any of the above
     *   - a `Closure` returning any of the above
     *
     * Multiple calls accumulate — non-Closure values are wrapped internally so
     * every channel composes the same way.
     *
     * @param  File|UploadedFile|array<File|UploadedFile>|Closure  $resolver
     */
    public function attachments(File|UploadedFile|array|Closure $resolver): static
    {
        if (! ($resolver instanceof Closure)) {
            $value = $resolver;
            $resolver = fn () => $value;
        }

        $this->attachmentClosures[] = $resolver;

        return $this;
    }

    /**
     * Resolve all configured attachment channels into a single array of Files\File.
     *
     * Field-bound channels read directly from the Livewire component's form
     * state (not from `$sourceData`, which is filtered to source fields only),
     * so any FileUpload field can be referenced without also listing it as a
     * source field.
     *
     * @param  array<string, mixed>  $userInput
     * @return array<int, File>
     */
    protected function resolveAttachments(array $userInput): array
    {
        // No attachment channel configured → nothing to read. Short-circuit
        // before touching the Livewire host, so attachment-free actions can run
        // headless (e.g. AiGenerateAction dispatched from a queued job).
        if ($this->resolveFieldList($this->attachmentFieldList) === []
            && $this->resolveFieldList($this->attachmentUserInputKeyList) === []
            && $this->attachmentClosures === []) {
            return [];
        }

        $disk = $this->resolveAttachmentDisk();
        $attachments = [];

        $livewire = $this->getLivewire();
        $schemaComponent = method_exists($this, 'resolveFormSchemaComponent')
            ? $this->resolveFormSchemaComponent()
            : null;

        foreach ($this->resolveFieldList($this->attachmentFieldList) as $field) {
            [$factoryClass, $holders] = $this->resolveAttachmentSource($field, $schemaComponent);
            // Each factory decides how to read its field — FileUploadFactory
            // reads raw $livewire->data so the `[uuid => TempFile]` shape
            // survives; everything else goes through the schema-based Get.
            // The form is not validated here, so apply its own path protection.
            $value = UploadPathGuard::withoutUnauthorizedPaths(
                $factoryClass::readState($livewire, $field, $schemaComponent),
                $holders,
            );
            $attachments = array_merge(
                $attachments,
                $factoryClass::toAttachments($value, $disk),
            );
        }

        foreach ($this->resolveFieldList($this->attachmentUserInputKeyList) as $key) {
            // UserInput modal fields aren't in the parent schema, so we can't
            // dispatch by component class for v1. Defaults to plain
            // FileUploadFactory; users with Spatie inside a UserInput modal
            // can supply a closure via attachments() instead.
            $attachments = array_merge(
                $attachments,
                FileUploadFactory::toAttachments($userInput[$key] ?? null, $disk),
            );
        }

        foreach ($this->attachmentClosures as $closure) {
            $resolved = $this->evaluate($closure);

            if ($resolved === null) {
                continue;
            }

            foreach (is_array($resolved) ? $resolved : [$resolved] as $item) {
                if ($item instanceof File) {
                    $attachments[] = $item;
                } elseif ($item instanceof UploadedFile) {
                    $attachments[] = FileUploadFactory::attachmentFromUpload($item);
                }
            }
        }

        return $attachments;
    }

    /**
     * Resolve the disk used to dereference persisted attachment paths.
     *
     * Override in the consuming class to point at a different disk.
     * `HasImageGenerationPipeline` overrides this to reuse the action's
     * configured image storage disk.
     */
    protected function resolveAttachmentDisk(): ?string
    {
        return null;
    }

    /**
     * Resolve the configured attachment channels plus the files supplied for
     * a single conversational refinement turn into a single `Files\File[]`.
     *
     * @param  array<string, mixed>  $userInput
     * @param  array<string, mixed>  $turnAttachments  Livewire `[uuid => TemporaryUploadedFile]` shape.
     * @return array<int, File>
     */
    protected function resolveAttachmentsForTurn(array $userInput, array $turnAttachments): array
    {
        return array_merge(
            $this->resolveAttachments($userInput),
            $this->resolveTurnAttachments($turnAttachments),
        );
    }

    /**
     * The files supplied with one refinement turn.
     *
     * @param  array<string, mixed>  $turnAttachments  Livewire `[uuid => TemporaryUploadedFile]` shape.
     * @return array<int, File>
     */
    protected function resolveTurnAttachments(array $turnAttachments): array
    {
        return FileUploadFactory::toAttachments(
            // Any request can fill this property: only uploads count, never a path.
            array_filter($turnAttachments, fn (mixed $file): bool => $file instanceof UploadedFile),
            $this->resolveAttachmentDisk(),
        );
    }

    /**
     * The factory that reads an attachment field, and the fields that hold the
     * state it reads. Found by state path, not by name: a field elsewhere with
     * the same name says nothing about this state. No fields when the form has
     * none for it (any more).
     *
     * @return array{class-string<ComponentFactory>, array<Field>}
     */
    private function resolveAttachmentSource(string $field, ?Component $schemaComponent): array
    {
        $rawPath = "data.{$field}";
        $relativePath = $schemaComponent?->resolveRelativeStatePath($field) ?? $rawPath;

        $fields = collect($this->getLivewire()->getCachedSchemas())
            ->filter()
            ->flatMap(fn (Schema $schema): array => $this->fieldsIn($schema));

        foreach (array_unique([$rawPath, $relativePath]) as $statePath) {
            // Sorted after the filter: visibility closures of other fields are not ours to run.
            $holders = $fields
                ->filter(fn (Field $component): bool => $component->getStatePath() === $statePath)
                ->sortBy(fn (Field $component): bool => $component->isHidden())
                ->values()
                ->all();

            if ($holders === []) {
                continue;
            }

            $factoryClass = app(ComponentFactoryResolver::class)->resolveFactoryClassForComponent($holders[0]) ?? FileUploadFactory::class;

            // Where a factory reads: see ComponentFactory::readState() and its override in FileUploadFactory.
            if ($statePath === (is_a($factoryClass, FileUploadFactory::class, true) ? $rawPath : $relativePath)) {
                return [$factoryClass, $holders];
            }
        }

        return [FileUploadFactory::class, []];
    }

    /**
     * Every field of a schema. Hidden ones too, as a request can change the
     * state that hides a field. Filament's `getFlatComponents()` keeps only the
     * last of several fields with the same state path.
     *
     * @return array<Field>
     */
    private function fieldsIn(Schema $schema): array
    {
        $fields = [];

        foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
            if ($component instanceof Field) {
                $fields[] = $component;
            }

            foreach ($component->getChildSchemas(withHidden: true) as $childSchema) {
                $fields = [...$fields, ...$this->fieldsIn($childSchema)];
            }
        }

        return $fields;
    }

    /**
     * Build display metadata (filenames) for chat-bubble attachment chips.
     *
     * UI-only concern: the returned shape is consumed by
     * `preview-conversational.blade.php` to render small chips inside the
     * user's message bubble. The persistent attachment channels live in
     * `resolveAttachments()`; this is purely for chat display.
     *
     * @param  array<string, mixed>  $turnAttachments
     * @return array<int, array{name: string}>
     */
    protected function extractAttachmentMetadata(array $turnAttachments): array
    {
        return array_values(array_map(
            fn ($file): array => ['name' => $file instanceof UploadedFile ? $file->getClientOriginalName() : 'file'],
            $turnAttachments,
        ));
    }

    /**
     * Resolve a stored field/key list (which may be an array, a Closure
     * returning a string or array, or a Closure returning null) into a flat
     * list of non-empty string names.
     *
     * @param  array<string>|Closure  $list
     * @return array<int, string>
     */
    private function resolveFieldList(array|Closure $list): array
    {
        $resolved = $list instanceof Closure ? $this->evaluate($list) : $list;

        if ($resolved === null) {
            return [];
        }

        return array_values(array_filter(
            (array) $resolved,
            fn ($name): bool => is_string($name) && filled($name),
        ));
    }
}
