<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\FormsComponent;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\HtmlString;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Concerns\InteractsWithSolarisPreview;
use Statikbe\FilamentSolaris\Support\Metadata\FieldAnnotation;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;

/**
 * Host for field-annotation tests (spec 47): consumer hints on some fields,
 * none on others, a repeater (with a nested repeater) and a builder whose
 * item fields carry their own actions.
 */
class AnnotationFormComponent extends FormsComponent
{
    use InteractsWithSolarisPreview;

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<int, array{metadata: array<string, mixed>, fieldName: string, value: mixed}> */
    public static array $annotationCalls = [];

    public function mount(): void
    {
        $this->form->fill([
            'title' => '',
            'body' => '',
            'summary' => '',
            'category' => null,
            'is_featured' => false,
            'tagline' => '',
            'headline' => '',
            'priority' => null,
            'word_count' => null,
            'topics' => [],
            'content' => null,
            'show_note' => true,
            'note' => '',
            'items' => [
                ['name' => 'First', 'tags' => [['label' => 'Tag A'], ['label' => 'Tag B']]],
                ['name' => 'Second', 'tags' => []],
            ],
            'blocks' => [
                ['type' => 'text', 'data' => ['heading' => 'Intro']],
                ['type' => 'text', 'data' => ['heading' => 'Outro']],
            ],
        ]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('title'),
                Textarea::make('body'),
                Textarea::make('summary')
                    ->hint('Consumer hint'),
                Select::make('category')
                    ->options([
                        'tech' => 'Technology',
                        'science' => 'Science',
                    ]),
                Toggle::make('is_featured')
                    ->hintColor('danger')
                    ->hintIcon('heroicon-o-star', tooltip: 'Theirs'),
                TextInput::make('tagline')
                    ->hint(fn (Get $get): string => 'Len '.strlen((string) $get('title'))),
                TextInput::make('headline')
                    ->hint(new HtmlString('<b>x</b>')),
                Select::make('priority')
                    ->options([1 => 'Low', 2 => 'High']),
                TextInput::make('word_count')
                    ->numeric(),
                CheckboxList::make('topics')
                    ->options([1 => 'Tech', 2 => 'Science']),
                RichEditor::make('content'),
                Toggle::make('show_note'),
                TextInput::make('note')
                    ->visible(fn (Get $get): bool => (bool) $get('show_note')),
                Repeater::make('items')
                    ->schema([
                        Grid::make()->schema([
                            TextInput::make('name')
                                ->suffixAction(
                                    AiFormAction::make('annotateItem')
                                        ->targetField('name')
                                        ->prompt('Improve the name.')
                                        ->fieldMetadata(EvidenceMetadata::make())
                                        ->annotateFields(),
                                ),
                        ]),
                        Repeater::make('tags')
                            ->schema([
                                TextInput::make('label')
                                    ->suffixAction(
                                        AiFormAction::make('annotateTag')
                                            ->targetField('label')
                                            ->prompt('Improve the label.')
                                            ->fieldMetadata(EvidenceMetadata::make())
                                            ->annotateFields(),
                                    ),
                            ]),
                    ]),
                Builder::make('blocks')
                    ->blocks([
                        Block::make('text')
                            ->schema([
                                TextInput::make('heading')
                                    ->suffixAction(
                                        AiFormAction::make('annotateBlock')
                                            ->targetField('heading')
                                            ->prompt('Improve the heading.')
                                            ->fieldMetadata(EvidenceMetadata::make())
                                            ->annotateFields(),
                                    ),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function annotateDirectAction(): AiFormAction
    {
        return AiFormAction::make('annotateDirect')
            ->sourceFields(['title', 'body'])
            ->targetFields(['summary', 'category'])
            ->prompt('Classify.')
            ->fieldMetadata(EvidenceMetadata::make())
            ->annotateFields();
    }

    /**
     * Wider target set for the rendering tests: adds a Toggle with consumer
     * colour/icon/tooltip and a field with a closure consumer hint.
     */
    public function annotateRenderAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateRender')
            ->targetFields(['summary', 'category', 'is_featured', 'tagline']);
    }

    /**
     * Targets fields whose Filament state casts change the written value
     * (int-keyed options, numeric input, rich content).
     */
    public function annotateCastAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateCast')
            ->targetFields(['priority', 'word_count', 'topics', 'content']);
    }

    public function annotateNoteAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateNote')
            ->targetFields(['note']);
    }

    public function annotatePreviewAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotatePreview')
            ->withSelectablePreview();
    }

    public function annotateOverrideAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateOverride')
            ->annotateFields(function (array $metadata, string $fieldName, mixed $value): FieldAnnotation {
                static::$annotationCalls[] = compact('metadata', 'fieldName', 'value');

                return new FieldAnnotation(color: 'success', text: 'From source', icon: Heroicon::ShieldCheck);
            });
    }

    public function annotateHtmlableAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateHtmlable')
            ->targetFields(['headline'])
            ->annotateFields(fn (): FieldAnnotation => new FieldAnnotation(color: 'info', text: '<i>ours</i>'));
    }

    public function annotateNullAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateNull')
            ->annotateFields(fn () => null);
    }

    public function annotateInvalidAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateInvalid')
            ->annotateFields(fn () => 'nope');
    }

    public function annotateNoMetadataAction(): AiFormAction
    {
        return AiFormAction::make('annotateNoMetadata')
            ->sourceFields(['title', 'body'])
            ->targetFields(['summary', 'category'])
            ->prompt('Classify.')
            ->annotateFields();
    }

    public function annotateClosureKeysAction(): AiFormAction
    {
        return $this->annotateDirectAction()
            ->name('annotateClosureKeys')
            ->fieldMetadata(fn (JsonSchemaTypeFactory $s) => [
                'evidence' => $s->string()->enum(['verbatim', 'derived'])->required(),
            ]);
    }

    /**
     * Server-side write of a raw annotation entry, for render-edge tests.
     */
    public function injectAnnotation(string $path, ?string $schema, mixed $value): void
    {
        $this->solarisFieldAnnotations[$path] = [
            'schema' => $schema,
            'annotation' => (new FieldAnnotation(color: 'success', text: 'Ghost'))->toArray(),
            'value' => $value,
        ];
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }
}
