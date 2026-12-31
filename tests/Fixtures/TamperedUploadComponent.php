<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\FormsComponent;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Concerns\InteractsWithSolarisPreview;
use Statikbe\FilamentSolaris\Support\UserInput;

/**
 * A page whose upload fields a request can fill with a path instead of an
 * upload: in the modal of every action that takes user input, and in the form.
 */
class TamperedUploadComponent extends FormsComponent
{
    use InteractsWithSolarisPreview;

    private const array UPLOADS = ['single', 'many', 'loose', 'looseMany', 'section', 'lazy', 'ownSchema', 'optedOut', 'preset'];

    /** @var array<string, mixed> */
    public array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form->model(new SeedCategory)->statePath('data')->schema([
            TextInput::make('title'),
            Textarea::make('summary'),
            Toggle::make('hide'),
            FileUpload::make('open')->multiple(),
            FileUpload::make('guarded')
                ->multiple()
                ->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => $file === 'templates/preset.pdf')
                ->hidden(fn ($get): bool => (bool) $get('hide')),
        ]);
    }

    public function generateAction(): AiGenerateAction
    {
        return $this->withUploads(AiGenerateAction::make('generate'))
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->extract()
            ->prompt('Read the categories.')
            ->createRecords()
            ->withPreview();
    }

    public function fillAction(): AiFormAction
    {
        return $this->withUploads(AiFormAction::make('fill'))->targetField('summary')->prompt('Summarize.');
    }

    public function imageAction(): ImageGenerationAction
    {
        return $this->withUploads(ImageGenerationAction::make('image'))->targetField('summary')->prompt('Draw.');
    }

    public function chatAction(): AiFormAction
    {
        return AiFormAction::make('chat')->targetField('summary')->prompt('Summarize.')->conversational();
    }

    public function readOpenAction(): AiFormAction
    {
        return AiFormAction::make('readOpen')->targetField('summary')->prompt('Summarize.')->attachmentField('open');
    }

    public function readGuardedAction(): AiFormAction
    {
        return AiFormAction::make('readGuarded')->targetField('summary')->prompt('Summarize.')->attachmentField('guarded');
    }

    /** Media Library's upload is not part of the modal's data unless the app asks for it. */
    public function mediaAction(): AiFormAction
    {
        return AiFormAction::make('media')
            ->record(fn (): ?Model => SpatieTestModel::query()->first())
            ->targetField('summary')
            ->prompt('Summarize.')
            ->userInput(UserInput::make()->fields([
                SpatieMediaLibraryFileUpload::make('photo'),
                SpatieMediaLibraryFileUpload::make('sent')->dehydrated(),
            ]))
            ->attachmentFromUserInput('sent');
    }

    /**
     * @template TAction of SolarisAction
     *
     * @param  TAction  $action
     * @return TAction
     */
    private function withUploads(SolarisAction $action): SolarisAction
    {
        return $action
            ->userInput(UserInput::make()->fields($this->uploadFields()))
            ->attachmentFromUserInput(self::UPLOADS);
    }

    /** @return array<Component> */
    private function uploadFields(): array
    {
        return [
            FileUpload::make('single')->disk('local')->directory('inbox'),
            FileUpload::make('many')->multiple()->disk('local')->directory('inbox'),
            FileUpload::make('loose')->storeFiles(false),
            FileUpload::make('looseMany')->multiple()->storeFiles(false),
            Section::make('Scans')->schema([Grid::make()->schema([FileUpload::make('section')->disk('local')])]),
            Section::make('Lazy')->schema(fn (): array => [FileUpload::make('lazy')->disk('local')]),
            Section::make('Own schema')->schema(fn (): Schema => Schema::make()->components(
                fn (): array => [FileUpload::make('ownSchema')->disk('local')],
            )),
            Repeater::make('pages')->defaultItems(0)->schema(fn (): array => [FileUpload::make('scan')->disk('local')]),
            FileUpload::make('optedOut')->disk('local')->preventFilePathTampering(false),
            FileUpload::make('preset')->disk('local')->preventFilePathTampering(
                allowFilePathUsing: fn (string $file): bool => $file === 'templates/preset.pdf',
            ),
        ];
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
    }
}
