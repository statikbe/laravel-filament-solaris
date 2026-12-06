<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\FormsComponent;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/**
 * Like a relation manager: one page class, mounted per owner record
 * (`getOwnerRecord()`), with a header AiGenerateAction ->withPreview().
 * A run staged under one owner must stay bound to it.
 */
class OwnedReviewGenerateComponent extends FormsComponent
{
    #[Locked]
    public int $ownerId;

    /** @var array<int, RowResult> */
    public static array $handled = [];

    public function getOwnerRecord(): Model
    {
        return SeedCategory::query()->findOrFail($this->ownerId);
    }

    public function reviewOwnedAction(): AiGenerateAction
    {
        return AiGenerateAction::make('reviewOwned')
            ->forModel(SeedCategory::class)
            ->only(['name', 'description'])
            ->sourceRecords(fn (): array => [['name' => $this->getOwnerRecord()->name.' child']])
            ->prompt('Describe.')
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
