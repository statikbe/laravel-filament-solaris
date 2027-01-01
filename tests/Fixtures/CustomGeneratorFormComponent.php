<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormsComponent;
use Filament\Schemas\Schema;
use Statikbe\FilamentSolaris\Concerns\InteractsWithSolarisPreview;

class CustomGeneratorFormComponent extends FormsComponent
{
    use InteractsWithSolarisPreview;

    /** @var array<string, mixed> */
    public array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'title' => '',
            'body' => '',
            'summary' => '',
        ]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('title')->required(),
                Textarea::make('body')->required(),
                Textarea::make('summary'),
            ])
            ->statePath('data');
    }

    public function generateCustomAction(): CustomGeneratorAiFormAction
    {
        return CustomGeneratorAiFormAction::make('generateCustom')
            ->sourceFields(['title', 'body'])
            ->targetField('summary')
            ->prompt('Summarize.');
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }

    public function refineCustomAction(): CustomGeneratorAiFormAction
    {
        return CustomGeneratorAiFormAction::make('refineCustom')
            ->sourceFields(['title', 'body'])
            ->targetField('summary')
            ->prompt('Summarize.')
            ->conversational();
    }
}
