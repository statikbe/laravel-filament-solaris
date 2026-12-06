<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\Components\TextInput;
use Filament\Forms\FormsComponent;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\UserInput;

/**
 * Another page with an action named like {@see ReviewGenerateComponent}'s
 * `reviewImport`, writing somewhere else: it must not act on that page's review.
 */
class OtherReviewGenerateComponent extends FormsComponent
{
    /** @var array<int, RowResult> */
    public static array $handled = [];

    public function reviewImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('reviewImport')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->sourceRecords([['name' => 'Acme'], ['name' => 'Bolt']])
            ->prompt('Describe.')
            ->userInput(UserInput::make()->fields([TextInput::make('tone')]))
            ->handleUsing(function (RowResult $result): void {
                static::$handled[] = $result;
            })
            ->withPreview();
    }

    public function render(): string
    {
        return '<div><x-filament-actions::modals /></div>';
    }
}
