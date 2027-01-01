<?php

use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Factories\CheckboxListFactory;
use Statikbe\FilamentSolaris\Factories\ComponentFactory;
use Statikbe\FilamentSolaris\Factories\RichEditorFactory;
use Statikbe\FilamentSolaris\Factories\SelectFactory;
use Statikbe\FilamentSolaris\Factories\TextFactory;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RepeaterFormComponent;

/* Spec 74 §6: how a factory gives its state to the AI, to read and to change. */

class SecretInput extends TextInput {}

class SecretInputFactory extends ComponentFactory
{
    public function responseSchema(JsonSchemaTypeFactory $schema): Type
    {
        return $schema->string()->required();
    }

    public function toFormValue(mixed $aiValue): mixed
    {
        return $aiValue;
    }

    public function toPromptContext(mixed $formValue): mixed
    {
        return 'for the preview';
    }

    public function toSourceContext(mixed $state): mixed
    {
        return blank($state) ? $state : str_repeat('*', strlen($state));
    }
}

it('lets the factory of a source field say what the AI reads, and leaves others as they are', function () {
    FilamentSolaris::registerFactory(SecretInput::class, SecretInputFactory::class);
    AiFormActionFake::reset();
    AiFormAction::fake(['title' => 'T']);
    RepeaterFormComponent::$fields = fn (): array => [
        TextInput::make('title'),
        SecretInput::make('pin'),
        Select::make('kind')->options(['n' => 'Noun']),
        CheckboxList::make('tags')->options(['a' => 'A']),
    ];
    RepeaterFormComponent::$configure = fn (AiFormAction $action): AiFormAction => $action->sourceFields(['pin', 'kind', 'tags'])->targetField('title');

    Livewire::test(RepeaterFormComponent::class)->set('data.pin', '1234')->set('data.kind', 'n')->callAction('fill');

    AiFormAction::assertCalledWith(fn (array $sourceData) => expect($sourceData)->toBe(['pin' => '****', 'kind' => 'n', 'tags' => []]));
});

it('gives a rich text to change with its formatting, and reads it back the same', function () {
    $factory = RichEditorFactory::make(RichEditor::make('body'));
    $state = $factory->toFormValue('<h2>Title</h2><p>Some <strong>bold</strong> text.</p>');

    expect($factory->toAiValue($state))->toBe('<h2>Title</h2><p>Some <strong>bold</strong> text.</p>')
        ->and($factory->toFormValue($factory->toAiValue($state)))->toBe($state)
        ->and($factory->toAiValue(null))->toBeNull();
});

it('gives options to change as their keys, as the schema lists them', function () {
    expect(SelectFactory::make(Select::make('kind')->options([1 => 'Noun']))->toAiValue(1))->toBe('1')
        ->and(SelectFactory::make(Select::make('kind')->options([1 => 'Noun']))->toAiValue(null))->toBeNull()
        ->and(CheckboxListFactory::make(CheckboxList::make('tags')->options([1 => 'A', 2 => 'B']))->toAiValue([2, 1]))->toBe(['2', '1'])
        ->and(TextFactory::make(TextInput::make('text'))->toAiValue('x'))->toBe('x');
});
