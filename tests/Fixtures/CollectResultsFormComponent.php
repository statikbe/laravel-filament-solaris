<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Forms\FormsComponent;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\UserInput;

/** Hosts one action (with a `note` user-input field) that each spec 56 test configures through the static builder. */
class CollectResultsFormComponent extends FormsComponent
{
    /** @var (Closure(AiGenerateAction): AiGenerateAction)|null */
    public static ?Closure $configure = null;

    public function collectAction(): AiGenerateAction
    {
        $action = AiGenerateAction::make('collect')
            ->userInput(UserInput::make()->fields([Textarea::make('note')]));

        return (self::$configure)($action);
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
