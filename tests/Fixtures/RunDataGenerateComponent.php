<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Closure;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Component;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

/**
 * A table page with one AiGenerateAction on every row (spec 70), built by the
 * test. It is built again on every request, as an app's own page does.
 */
class RunDataGenerateComponent extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    /** @var (Closure(): AiGenerateAction)|null */
    public static ?Closure $makeAction = null;

    public function table(Table $table): Table
    {
        return $table
            ->query(SeedCategory::query())
            ->columns([TextColumn::make('name')])
            ->recordActions([(static::$makeAction)()]);
    }

    public function render(): string
    {
        return '<div>{{ $this->table }}<x-filament-actions::modals /></div>';
    }
}
