<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Filament\Actions\Action;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Statikbe\FilamentSolaris\Support\PreviewSelection;

/**
 * Adds the full preview-modal lifecycle to a Solaris action.
 */
trait HasPreviewModal
{
    /**
     * Whether preview mode is enabled (e.g. via `->withPreview()`).
     */
    abstract public function shouldPreview(): bool;

    /**
     * Whether a user-input form is configured for the action.
     */
    abstract public function hasUserInput(): bool;

    /**
     * Check if the Livewire component has pending preview data.
     */
    protected function hasPreviewData(): bool
    {
        // Filament 5.12.5+ resolves the schema of a nested (repeater item) action
        // before its Livewire component is attached.
        $livewire = $this->getLivewire();

        return $livewire !== null
            && property_exists($livewire, 'solarisPreviewData') && $livewire->solarisPreviewData !== null;
    }

    /**
     * The user input fields, gone when the preview is there. In the request that
     * made it Filament still has the schema with them, and would show them below.
     *
     * @param  array<Component>  $fields
     * @return array<Component>
     */
    protected function hiddenOncePreviewed(array $fields): array
    {
        return $fields === [] ? [] : [Group::make($fields)->visible(fn (): bool => ! $this->hasPreviewData())];
    }

    /**
     * Whether the modal is in the loading state — preview enabled, no user
     * input form to gate execution, and no preview data yet.
     */
    protected function isPreviewLoading(): bool
    {
        return $this->shouldPreview() && ! $this->hasUserInput() && ! $this->hasPreviewData();
    }

    /**
     * Whether the active preview is in conversational refinement mode.
     */
    protected function isConversationalPreview(): bool
    {
        if (! $this->hasPreviewData()) {
            return false;
        }

        return (bool) ($this->getLivewire()->solarisPreviewData['isConversational'] ?? false);
    }

    /**
     * Whether Accept needs at least one ticked item — selection is on and
     * every previewed item is selectable, so an empty tick list writes nothing.
     *
     * @param  array<string, mixed>  $previewData
     */
    protected function previewRequiresSelection(array $previewData): bool
    {
        if (! isset($previewData['selectable'])) {
            return false;
        }

        return PreviewSelection::requiresSelection(array_keys($previewData['displays']), $previewData['selectable']);
    }

    /**
     * Badge HTML per field, shown beside the field label in the preview.
     * Computed at render time; never stored in the preview data.
     *
     * @param  array<string, mixed>  $previewData
     * @return array<string, Htmlable>
     */
    protected function getPreviewBadges(array $previewData): array
    {
        return [];
    }

    /**
     * Render a Solaris preview view by short name.
     *
     * @param  array<string, mixed>  $data
     */
    protected function previewView(string $name, array $data = []): View
    {
        /** @var view-string $viewName */
        $viewName = "filament-solaris::{$name}";

        return view($viewName, $data);
    }

    /**
     * {@inheritDoc}
     */
    public function getModalContent(): View|Htmlable|null
    {
        if ($this->hasPreviewData()) {
            $previewData = $this->getLivewire()->solarisPreviewData;

            if ($this->isConversationalPreview()) {
                return $this->previewView('preview-conversational', [
                    'displays' => $previewData['displays'],
                    'messages' => $previewData['messages'] ?? [],
                    'selectable' => $previewData['selectable'] ?? null,
                    'metadata' => $previewData['metadata'] ?? null,
                    'badges' => $this->getPreviewBadges($previewData),
                    'requiresSelection' => $this->previewRequiresSelection($previewData),
                ]);
            }

            return $this->previewView('preview-modal', [
                'displays' => $previewData['displays'],
                'selectable' => $previewData['selectable'] ?? null,
                'metadata' => $previewData['metadata'] ?? null,
                'badges' => $this->getPreviewBadges($previewData),
            ]);
        }

        if ($this->isPreviewLoading()) {
            return $this->previewView('preview-loading');
        }

        return parent::getModalContent();
    }

    /**
     * {@inheritDoc}
     */
    public function getModalContentFooter(): View|Htmlable|null
    {
        if (! $this->hasPreviewData()) {
            return parent::getModalContentFooter();
        }

        if ($this->isConversationalPreview()) {
            return null;
        }

        return $this->previewView('preview-modal-footer', [
            'requiresSelection' => $this->previewRequiresSelection($this->getLivewire()->solarisPreviewData),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function getModalHeading(): string|Htmlable
    {
        if ($this->hasPreviewData()) {
            return filament_solaris_trans('preview.modal_heading');
        }

        return parent::getModalHeading();
    }

    /**
     * {@inheritDoc}
     */
    public function getModalSubmitAction(): ?Action
    {
        if ($this->hasPreviewData() || $this->isPreviewLoading()) {
            return null;
        }

        return parent::getModalSubmitAction();
    }

    /**
     * {@inheritDoc}
     */
    public function getModalCancelAction(): ?Action
    {
        if ($this->hasPreviewData() || $this->isPreviewLoading()) {
            return null;
        }

        return parent::getModalCancelAction();
    }
}
