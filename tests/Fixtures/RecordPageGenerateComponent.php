<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\FormsComponent;
use Illuminate\Database\Eloquent\Model;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

/**
 * A page about one record, whose header action gets that record the way an edit
 * page gives it: as the page's default action record.
 */
class RecordPageGenerateComponent extends FormsComponent
{
    /** @var (Closure(): AiGenerateAction)|null */
    public static ?Closure $makeAction = null;

    public ?SeedCategory $record = null;

    public function headerAction(): AiGenerateAction
    {
        return (static::$makeAction)()->name('header');
    }

    public function getDefaultActionRecord(Action $action): ?Model
    {
        return $this->record;
    }

    public function render(): string
    {
        return '<div>{{ $this->headerAction }}<x-filament-actions::modals /></div>';
    }
}
