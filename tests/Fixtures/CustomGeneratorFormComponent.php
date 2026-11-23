<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormsComponent;
use Filament\Schemas\Schema;

class CustomGeneratorFormComponent extends FormsComponent
{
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
}
