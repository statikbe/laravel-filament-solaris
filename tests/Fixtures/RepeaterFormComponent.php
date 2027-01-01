<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Closure;
use Filament\Forms\FormsComponent;
use Filament\Schemas\Schema;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Concerns\InteractsWithSolarisPreview;

/** An edit page of a {@see WordList}, with the form and the `fill` action the test gives (spec 66). */
class RepeaterFormComponent extends FormsComponent
{
    use InteractsWithSolarisPreview;

    /** @var Closure(): array<mixed> */
    public static Closure $fields;

    /** @var Closure(AiFormAction): AiFormAction */
    public static Closure $configure;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?int $listId = null;

    public function mount(?int $listId = null): void
    {
        $this->listId = $listId;
        $list = $this->getRecord();
        $list === null ? $this->form->fill() : $this->form->fill($list->attributesToArray());
    }

    public function getRecord(): ?WordList
    {
        return $this->listId === null ? null : WordList::query()->find($this->listId);
    }

    public function form(Schema $form): Schema
    {
        return $form->components((static::$fields)())->statePath('data')->model($this->getRecord() ?? WordList::class);
    }

    public function fillAction(): AiFormAction
    {
        return (static::$configure)(AiFormAction::make('fill')->prompt('List the words.'));
    }

    public function save(): void
    {
        $this->form->getState();
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
    }
}
