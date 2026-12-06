<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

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
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/**
 * A table page with a record-scoped (per-row) AiGenerateAction ->withPreview():
 * a run staged on one row's record must stay bound to that record.
 */
class ReviewRowGenerateComponent extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    /** @var array<int, RowResult> */
    public static array $handled = [];

    public function table(Table $table): Table
    {
        return $table
            ->query(SeedCategory::query())
            ->columns([TextColumn::make('name')])
            ->recordActions([
                AiGenerateAction::make('reviewRow')
                    ->forModel(SeedCategory::class)
                    ->only(['name', 'description'])
                    ->sourceRecords(fn (SeedCategory $record): array => [['name' => $record->name.' child']])
                    ->prompt('Describe.')
                    ->handleUsing(function (RowResult $result): void {
                        static::$handled[] = $result;
                    })
                    ->withPreview(),
                // Spec 60: the same review staged on the queue.
                AiGenerateAction::make('queuedRow')
                    ->forModel(SeedCategory::class)
                    ->only(['name', 'description'])
                    ->sourceRecords(fn (SeedCategory $record): array => [['name' => $record->name.' child']])
                    ->prompt('Describe.')
                    ->createRecords()
                    ->withPreview()
                    ->queued(),
            ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->table }}<x-filament-actions::modals /></div>';
    }
}
