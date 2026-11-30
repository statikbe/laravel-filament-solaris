<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Forms\FormsComponent;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\UserInput;

/** Hosts one action whose queue options each test configures through the static builder. */
class QueueOptionsFormComponent extends FormsComponent
{
    /** @var (Closure(AiGenerateAction): AiGenerateAction)|null */
    public static ?Closure $configure = null;

    public function queueOptionsAction(): AiGenerateAction
    {
        $action = AiGenerateAction::make('queueOptions')
            ->prompt('Name it.')
            ->forModel(SeedCategory::class)
            ->userInput(UserInput::make()->fields([Textarea::make('lane')]))
            ->sourceRecords([['name' => 'A'], ['name' => 'B']])
            ->batchSize(10)
            ->createRecords();

        return (self::$configure)($action);
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
