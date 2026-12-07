<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\FormsComponent;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

/**
 * A page hosting AiGenerateAction ->withPreview() + ->queued() actions (spec 60):
 * the run is staged on the queue and reviewed on the review page.
 */
class QueuedReviewGenerateComponent extends FormsComponent
{
    /** Generates two categories from scratch: nothing the stored config cannot carry. */
    public function queuedSeedAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedSeed')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->count(2)
            ->prompt('Invent categories.')
            ->createRecords()
            ->withPreview()
            ->queued();
    }

    public function queuedSeedGatedAction(): AiGenerateAction
    {
        return $this->queuedSeedAction()->name('queuedSeedGated')->queued(fn (): bool => true);
    }

    /** The same action staged inline (the spec 59 overlay). */
    public function inlineSeedAction(): AiGenerateAction
    {
        return $this->queuedSeedAction()->name('inlineSeed')->queued(false);
    }

    /** A closure prompt over the rows: only a configurator can restore it. */
    public function queuedImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedImport')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->sourceRecords([['name' => 'Acme'], ['name' => 'Bolt']])
            ->prompt(fn (array $rows): string => 'Describe '.count($rows).' categories.')
            ->createRecords()
            ->withPreview()
            ->queued();
    }

    public function queuedImportGatedAction(): AiGenerateAction
    {
        return $this->queuedImportAction()->name('queuedImportGated')->queued(fn (): bool => true);
    }

    /** Inline, closure prompt, no configurator: only the overlay (rebuilding from the action) can host its review. */
    public function inlineImportAction(): AiGenerateAction
    {
        return $this->queuedImportAction()->name('inlineImport')->queued(false);
    }

    public function configuredImportAction(): AiGenerateAction
    {
        return $this->queuedImportAction()->name('configuredImport')->reviewUsing(RecordingStagedRunConfigurator::class);
    }

    public function configuredInlineImportAction(): AiGenerateAction
    {
        return $this->configuredImportAction()->name('configuredInlineImport')->queued(false);
    }

    public function render(): string
    {
        return '<div><x-filament-actions::modals /></div>';
    }
}
