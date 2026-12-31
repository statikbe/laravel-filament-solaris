<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\Components\TextInput;
use Filament\Forms\FormsComponent;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Files\Base64Image;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\UserInput;

/**
 * An app-owned page hosting AiGenerateAction ->withPreview() actions (spec 59):
 * it knows nothing about the review — the action brings its own overlay.
 */
class ReviewGenerateComponent extends FormsComponent
{
    /** How many times the counted action's ->sourceRecords() closure ran. */
    public static int $sourceResolved = 0;

    public function reviewCountedAction(): AiGenerateAction
    {
        return AiGenerateAction::make('reviewCounted')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->sourceRecords(function (): array {
                static::$sourceResolved++;

                return [['name' => 'Acme'], ['name' => 'Bolt']];
            })
            ->prompt('Describe.')
            ->createRecords()
            ->withPreview();
    }

    public function reviewImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('reviewImport')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->sourceRecords([
                ['name' => 'Acme'],
                ['name' => 'Bolt'],
            ])
            ->prompt(fn (array $rows, array $userInput) => 'Describe '.count($rows).' categories in a '.($userInput['tone'] ?? 'plain').' tone.')
            ->userInput(UserInput::make()->fields([TextInput::make('tone')]))
            ->createRecords()
            ->withPreview();
    }

    /** Spec 69: a review run with a file. */
    public function reviewFileImportAction(): AiGenerateAction
    {
        return $this->reviewImportAction()->name('reviewFileImport')
            ->attachments((new Base64Image(base64_encode('the-photo'), 'image/png'))->as('page.png'));
    }

    /** Spec 61: a review run with field metadata. */
    public function reviewMetadataImportAction(): AiGenerateAction
    {
        return $this->reviewImportAction()->name('reviewMetadataImport')->fieldMetadata();
    }

    /** A second action with a modal form on this page. */
    public function reviewImportCopyAction(): AiGenerateAction
    {
        return $this->reviewImportAction()->name('reviewImportCopy');
    }

    public function reviewSeedAction(): AiGenerateAction
    {
        return AiGenerateAction::make('reviewSeed')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->count(2)
            ->prompt('Invent categories.')
            ->createRecords()
            ->withPreview();
    }

    public function reviewSlideOverAction(): AiGenerateAction
    {
        return $this->reviewSeedAction()->name('reviewSlideOver')->previewSlideOver();
    }

    public function reviewSingleCallAction(): AiGenerateAction
    {
        return AiGenerateAction::make('reviewSingleCall')
            ->prompt('x')
            ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['a' => $s->string()])
            ->handleUsing(fn (array $data) => null)
            ->withPreview();
    }

    public function plainImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('plainImport')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->sourceRecords([['name' => 'Acme']])
            ->prompt('Describe.')
            ->createRecords();
    }

    public function render(): string
    {
        return '<div><x-filament-actions::modals /></div>';
    }
}
