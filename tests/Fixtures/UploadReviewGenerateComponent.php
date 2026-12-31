<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormsComponent;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\UserInput;

/**
 * A page whose review actions read records from files uploaded in the action's
 * modal. The uploads are not stored by Filament, so the user input holds the
 * upload objects themselves.
 */
class UploadReviewGenerateComponent extends FormsComponent
{
    /** With a handler, the stored config carries the user input. */
    public function importDocumentsAction(): AiGenerateAction
    {
        return $this->documentsAction('importDocuments')->handleUsing(RecordingChunkHandler::class);
    }

    public function queuedImportDocumentsAction(): AiGenerateAction
    {
        return $this->documentsAction('queuedImportDocuments')->createRecords()->queued();
    }

    /** Invents one record per upload. Reads the uploads again on every review operation. */
    public function countDocumentsAction(): AiGenerateAction
    {
        return $this->uploadAction('countDocuments')
            ->count(fn (array $userInput): int => count($userInput['documents']))
            ->prompt('Invent categories.')
            ->createRecords();
    }

    public function queuedCountDocumentsAction(): AiGenerateAction
    {
        return $this->countDocumentsAction()->name('queuedCountDocuments')->queued();
    }

    public function describeDocumentsAction(): AiGenerateAction
    {
        return $this->uploadAction('describeDocuments')->extract()->prompt(self::pagesPrompt(...))->createRecords();
    }

    /** On the queue, a closure prompt needs a configurator that restores it. */
    public function queuedDescribeDocumentsAction(): AiGenerateAction
    {
        return $this->describeDocumentsAction()
            ->name('queuedDescribeDocuments')
            ->queued()
            ->reviewUsing(RecordingStagedRunConfigurator::class);
    }

    /** @param  array<string, mixed>  $userInput */
    public static function pagesPrompt(array $userInput): string
    {
        return 'Read the '.count($userInput['documents']).' pages.';
    }

    /** One upload instead of a list, and no review. */
    public function importDocumentAction(): AiGenerateAction
    {
        return AiGenerateAction::make('importDocument')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->userInput(UserInput::make()->fields([FileUpload::make('document')->storeFiles(false)]))
            ->attachmentFromUserInput('document')
            ->extract()
            ->prompt('Read the categories.')
            ->createRecords();
    }

    private function documentsAction(string $name): AiGenerateAction
    {
        return $this->uploadAction($name)
            ->extract()
            ->prompt('Read the categories.')
            ->reviewUsing(RecordingStagedRunConfigurator::class);
    }

    private function uploadAction(string $name): AiGenerateAction
    {
        return AiGenerateAction::make($name)
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->userInput(UserInput::make()->fields([
                FileUpload::make('documents')->multiple()->storeFiles(false),
                TextInput::make('tone'),
            ]))
            ->attachmentFromUserInput('documents')
            ->withPreview();
    }

    public function render(): string
    {
        return '<div><x-filament-actions::modals /></div>';
    }
}
