<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Filament\Forms\Components\Field;
use Livewire\Attributes\Locked;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Support\Metadata\FieldAnnotation;
use Statikbe\FilamentSolaris\Support\Metadata\FieldAnnotationDecorator;

/**
 * Wires a Livewire component for Solaris's preview / conversational modal.
 *
 * Add this trait to the Livewire component that hosts a form using
 * `->withPreview()` or `->conversational()` actions. Solaris's runtime
 * validation throws if the trait is missing (see
 * {@see SolarisAction::validatePreviewConfiguration()}).
 *
 * The trait's public properties and methods exist so the preview-modal
 * Blade views and the conversational chat Alpine binding can entangle and
 * dispatch into the Livewire component — they're plumbing for the modal,
 * not part of the user-facing API. Consumer code typically only ever
 * `use`s the trait; it doesn't call the methods directly.
 */
trait InteractsWithSolarisPreview
{
    /**
     * Preview data stored between halt() and accept/discard.
     *
     * Locked: only the server writes it, so values, labels, metadata and
     * image paths reach Accept exactly as the AI call produced them.
     *
     * @internal Livewire-entangled state for the preview modal Blade view.
     *
     * @var array{values: array<string, mixed>, displays: array<string, array<string, string>>, filledLabels: array<string>, failedLabels: array<string>, actionName: string}|null
     */
    #[Locked]
    public ?array $solarisPreviewData = null;

    /**
     * The fields the user ticked in a selectable preview; null when the
     * preview has no selection. The one piece of preview state the client
     * may change, so every read treats it as untrusted.
     *
     * @internal Livewire-entangled state for the preview checkboxes.
     *
     * @var array<int, string>|null
     */
    public ?array $solarisPreviewSelected = null;

    /**
     * Annotations of fields an `->annotateFields()` action wrote, keyed by
     * the field's absolute state path. Each entry holds the root schema's
     * key, the annotation ({@see FieldAnnotation::toArray()}) and the field's
     * state right after the write (after Filament's state casts), so the
     * annotation can be dropped once the field is edited.
     *
     * Locked: only the server writes it. Lives in Livewire state only —
     * never persisted.
     *
     * @internal Read by the trait to annotate the written fields.
     *
     * @var array<string, array{schema: ?string, annotation: array<string, mixed>, value: mixed}>
     */
    #[Locked]
    public array $solarisFieldAnnotations = [];

    /**
     * Files attached to the next conversational refinement turn.
     *
     * Holds the standard Livewire file-upload shape
     * (`[uuid => TemporaryUploadedFile, ...]`) until consumed by `refine()`.
     *
     * @internal Livewire-entangled state for the conversational chat UI.
     *
     * @var array<string, mixed>
     */
    public array $solarisRefinementAttachments = [];

    /**
     * Re-apply stored field annotations as form hints on every render.
     *
     * Filament rebuilds schemas per request, so hints set at write time would
     * show for one render only. An annotation shows while the field's state
     * still equals the value written; editing the field hides it.
     *
     * Public only because Livewire calls trait-scoped hooks from outside. A
     * client could call it directly, but it only decorates this request's
     * schema and changes no state.
     *
     * @internal Livewire trait-scoped `rendering` hook (doesn't shadow a host's own `rendering()`).
     */
    public function renderingInteractsWithSolarisPreview(): void
    {
        if ($this->solarisFieldAnnotations === []) {
            return;
        }

        $schemaNames = array_unique(array_filter(array_column($this->solarisFieldAnnotations, 'schema')));

        foreach ($schemaNames as $schemaName) {
            $schema = $this->getSchema($schemaName);

            if ($schema === null) {
                continue;
            }

            FieldAnnotationDecorator::decorate($schema, function (Field $component) use ($schemaName): ?FieldAnnotation {
                $statePath = $component->getStatePath();
                $entry = $this->solarisFieldAnnotations[$statePath] ?? null;

                if ($entry === null || $entry['schema'] !== $schemaName || data_get($this, $statePath) !== $entry['value']) {
                    return null;
                }

                return FieldAnnotation::fromArray($entry['annotation']);
            });
        }
    }

    /**
     * Accept the preview and apply values to the form.
     *
     * Delegates to the mounted action's acceptPreview() method, allowing
     * each action type to handle acceptance differently (e.g. AiFormAction
     * writes field values, ImageGenerationAction stores and writes images).
     *
     * @internal Dispatched from the preview modal's Accept button via Livewire.
     */
    public function solarisAcceptPreview(): void
    {
        if ($this->solarisPreviewData === null) {
            return;
        }

        $data = $this->solarisPreviewData;

        if ($this->solarisPreviewSelected !== null) {
            $data['selected'] = $this->solarisPreviewSelected;
        }

        $this->solarisPreviewData = null;
        $this->solarisPreviewSelected = null;

        $action = $this->getMountedAction();

        if ($action !== null && method_exists($action, 'acceptPreview')) {
            $action->acceptPreview($data);
        }

        $this->unmountAction();
    }

    /**
     * Refine the preview results with a conversational follow-up message.
     *
     * @internal Dispatched from the conversational chat send button via Livewire.
     */
    public function solarisRefinePreview(string $message): void
    {
        if ($this->solarisPreviewData === null) {
            return;
        }

        if (! ($this->solarisPreviewData['isConversational'] ?? false)) {
            return;
        }

        $action = $this->getMountedAction();

        if ($action === null || ! method_exists($action, 'refine')) {
            return;
        }

        $turnAttachments = $this->solarisRefinementAttachments;
        $this->solarisRefinementAttachments = [];

        $action->refine($message, $turnAttachments);

        $this->dispatch('solaris-clear-refinement-attachments');
    }

    /**
     * Discard the preview and close the modal.
     *
     * @internal Dispatched from the preview modal's Cancel/Discard button via Livewire.
     */
    public function solarisDiscardPreview(): void
    {
        $this->solarisPreviewData = null;
        $this->solarisPreviewSelected = null;
        $this->unmountAction();
    }

    /**
     * Clean up preview data when the action is unmounted.
     *
     * The parameter is typed widely enough to be a valid override of both Filament
     * signatures (`bool $canCancelParentActions = true` before 5.12,
     * `bool|string|null $cancelParentActions = null` from 5.12), and the arguments
     * are forwarded exactly as given: the meaning of `true` changed in 5.12 (from
     * "may cancel parents" to "cancel all parents"), so an omitted argument must
     * stay omitted for each version to apply its own default.
     *
     * @internal Filament hook — invoked by the action lifecycle, not by user code.
     */
    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        $this->solarisPreviewData = null;
        $this->solarisPreviewSelected = null;
        $this->solarisRefinementAttachments = [];

        parent::unmountAction(...func_get_args());
    }
}
