<?php

use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Events\PromptingAgent;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
use Statikbe\FilamentSolaris\Factories\ComponentFactory;
use Statikbe\FilamentSolaris\Factories\TextFactory;
use Statikbe\FilamentSolaris\Support\UserInput;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RepeaterFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\Word;
use Statikbe\FilamentSolaris\Tests\Fixtures\WordCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\WordExample;
use Statikbe\FilamentSolaris\Tests\Fixtures\WordList;

/* Spec 66: an AiFormAction fills a repeater. */

beforeEach(function () {
    foreach (['word_lists', 'words', 'word_categories', 'word_examples'] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('word_lists', function ($table) {
        $table->id();
        $table->string('title')->nullable();
    });
    Schema::create('words', function ($table) {
        $table->id();
        $table->foreignId('list_id')->nullable();
        $table->string('text')->nullable();
        $table->string('answer')->nullable();
        $table->string('kind')->nullable();
        $table->foreignId('category_id')->nullable();
        $table->integer('sort')->default(0);
    });
    Schema::create('word_categories', function ($table) {
        $table->id();
        $table->string('name');
    });
    Schema::create('word_examples', function ($table) {
        $table->id();
        $table->foreignId('word_id');
        $table->string('sentence');
    });

    Event::listen(PromptingAgent::class, function (PromptingAgent $event): void {
        $this->asked = (new ObjectType($event->prompt->agent->schema(new JsonSchemaTypeFactory)))->toArray();
    });

    WordCategory::create(['name' => 'Noun']);
    WordCategory::create(['name' => 'Verb']);
    $this->list = WordList::create(['title' => 'Dictation']);
    $this->list->words()->createMany([['text' => 'old1', 'answer' => 'old1', 'sort' => 1], ['text' => 'old2', 'answer' => 'old2', 'sort' => 2]]);
});

afterEach(function () {
    foreach (['word_lists', 'words', 'word_categories', 'word_examples'] as $table) {
        Schema::dropIfExists($table);
    }
});

/** The words of a list, as records. */
function wordsRepeater(): Repeater
{
    return Repeater::make('words')->relationship()->orderColumn('sort')->schema([
        Section::make('Word')->schema([
            TextInput::make('text')->required(),
            Grid::make(2)->schema([
                TextInput::make('answer'),
                Select::make('kind')->options(['n' => 'Noun', 'v' => 'Verb'])->default('v'),
            ]),
        ]),
        Select::make('category_id')->label('Category')->relationship('category', 'name'),
    ]);
}

/** @param  array<mixed>|Closure  $fields */
function wordForm(array|Closure $fields, array $answer, ?Closure $configure = null, ?int $listId = null): Testable
{
    AiFormActionFake::reset();
    AiFormAction::fake($answer);
    RepeaterFormComponent::$fields = $fields instanceof Closure ? $fields : fn (): array => $fields;
    RepeaterFormComponent::$configure = $configure ?? fn (AiFormAction $action): AiFormAction => $action->targetField('words');

    return Livewire::test(RepeaterFormComponent::class, ['listId' => $listId]);
}

/** The schema of the words as the AI was asked for them, so before they were written. */
function askedItems(string $field = 'words'): array
{
    return test()->asked['properties'][$field];
}

// ── Asking ───────────────────────────────────────────────────────

it('asks for the item fields it can fill, each as its own factory does', function () {
    wordForm(fn (): array => [TextInput::make('title'), Repeater::make('words')->relationship()->schema([
        Section::make('x')->schema([TextInput::make('text'), Textarea::make('answer')]),
        Toggle::make('easy'),
        Select::make('kind')->options(['n' => 'Noun', 'v' => 'Verb']),
        Select::make('category_id')->relationship('category', 'name'),
        // Would read `old2` on Filament's shared template.
        Select::make('level')->options(fn (Get $get): array => $get('text') === null ? ['1' => 'For '.$get('../../title')] : ['9' => 'Wrong item']),
        TextInput::make('only_old')->visible(fn (Get $get): bool => $get('text') === 'old2'),
        TextInput::make('off')->disabled(),
        TextInput::make('helper')->dehydrated(false),
        Hidden::make('secret'),
        FileUpload::make('file'),
        KeyValue::make('unknown'),
    ])], ['words' => []], listId: $this->list->id)->callAction('fill');

    $schema = askedItems();

    expect($schema['type'])->toBe('array')
        ->and(array_keys($schema['items']['properties']))->toBe(['text', 'answer', 'easy', 'kind', 'category_id', 'level'])
        ->and($schema['items']['required'])->toBe(['text', 'answer', 'easy', 'kind', 'category_id', 'level'])
        ->and($schema['items']['properties']['kind']['enum'])->toBe(['n', 'v'])
        ->and($schema['items']['properties']['category_id']['enum'])->toBe(['1', '2'])
        ->and($schema['items']['properties']['level']['description'])->toContain('For Dictation');
});

it('asks for the chosen item fields only, and with their hints and scopes', function () {
    wordForm(fn (): array => [wordsRepeater()], ['words' => []], fn (AiFormAction $action): AiFormAction => $action->targetField('words')
        ->targetItemFields('words', ['answer', 'category_id'])
        ->targetHint('words', 'In reading order.')
        ->targetHint('words.answer', 'Without the article.')
        ->targetScope('words.category_id', fn ($query) => $query->where('name', 'Verb')), $this->list->id)->callAction('fill');

    expect(askedItems()['description'])->toBe('In reading order.')
        ->and(array_keys(askedItems()['items']['properties']))->toBe(['answer', 'category_id'])
        ->and(askedItems()['items']['properties']['answer']['description'])->toBe('Without the article.')
        ->and(askedItems()['items']['properties']['category_id']['enum'])->toBe(['2']);
});

it('limits the options of a select to its scope', function (bool $searchable) {
    wordForm(fn (): array => [Select::make('category_id')->relationship('category', 'name')->searchable($searchable)], ['category_id' => '2'], fn (AiFormAction $action): AiFormAction => $action
        ->targetField('category_id')->targetScope('category_id', fn ($query) => $query->where('name', 'Verb')))->callAction('fill');

    expect(askedItems('category_id')['enum'])->toBe(['2']);
})->with([false, true]);

it('offers the options of a relationship select the user can pick, by its own query', function (bool $searchable, bool $onRecord) {
    WordCategory::create(['name' => 'Other tenant']);
    wordForm(fn (): array => [Select::make('category_id')->relationship('category', 'name', fn ($query) => $query->where('name', '!=', 'Other tenant'))->searchable($searchable)], ['category_id' => '2'],
        fn (AiFormAction $action): AiFormAction => $action->targetField('category_id'), $onRecord ? $this->list->id : null)->callAction('fill');

    expect(askedItems('category_id')['enum'])->toBe(['1', '2']);
})->with([false, true])->with([false, true]);

it('fills a multi-select relationship of an item, which Filament saves by itself', function () {
    wordForm(fn (): array => [Repeater::make('words')->relationship()->schema([TextInput::make('text'), Select::make('examples')->multiple()->relationship('examples', 'sentence')])],
        ['words' => []], listId: $this->list->id)->callAction('fill');

    expect(array_keys(askedItems()['items']['properties']))->toBe(['text', 'examples']);
});

it('leaves out the fields of a hidden section', function () {
    wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text'), Section::make('Admin')->visible(false)->schema([Grid::make()->schema([TextInput::make('secret')])])])], ['words' => []])->callAction('fill');

    expect(array_keys(askedItems()['items']['properties']))->toBe(['text']);
});

it('narrows preloaded options beyond the first ones, by the key of the relation, and loads them once', function () {
    foreach (range(1, 60) as $i) {
        WordCategory::create(['name' => "Category {$i}"]);
    }
    $queries = 0;
    wordForm(fn (): array => [Repeater::make('words')->relationship()->schema([TextInput::make('text'), Select::make('category_id')->relationship('category', 'name')->searchable()->preload()])],
        ['words' => array_fill(0, 30, ['text' => 'x', 'category_id' => '62'])],
        fn (AiFormAction $action): AiFormAction => $action->targetField('words')->withPreview()->targetScope('words.category_id', fn ($query) => $query->where('name', 'Category 60')), $this->list->id)
        ->tap(function () use (&$queries): void {
            DB::listen(function ($query) use (&$queries): void {
                $queries += (int) str_contains($query->sql, 'word_categories');
            });
        })->callAction('fill');

    expect(askedItems()['items']['properties']['category_id']['enum'])->toBe(['62'])->and($queries)->toBeLessThan(15);
});

it('narrows the options of a relation with a key of its own', function () {
    WordList::resolveRelationUsing('kindCategory', fn (WordList $list) => $list->belongsTo(WordCategory::class, 'title', 'name'));
    wordForm(fn (): array => [Select::make('title')->relationship('kindCategory', 'name')], ['title' => 'Verb'],
        fn (AiFormAction $action): AiFormAction => $action->targetField('title')->targetScope('title', fn ($query) => $query->where('name', 'Verb')))->callAction('fill');

    expect(askedItems('title')['enum'])->toBe(['Verb']);
});

it('fails before the AI call on a schema closure that gives no schema', function (string $field) {
    $page = wordForm(fn (): array => [TextInput::make('title'), Repeater::make('words')->schema([TextInput::make('text')])], [], fn (AiFormAction $action): AiFormAction => $action->targetFields(['title', 'words'])->targetSchema($field, fn () => 'x'));

    expect(fn () => $page->callAction('fill'))->toThrow(InvalidArgumentException::class, 'must return a');
})->with(['title', 'words.text']);

it('refuses item fields it cannot fill', function (string $field, string $why) {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text'), TextInput::make('off')->disabled(), FileUpload::make('file'), KeyValue::make('map')])],
        ['words' => []], fn (AiFormAction $action): AiFormAction => $action->targetField('words')->targetItemFields('words', [$field]));

    expect(fn () => $page->callAction('fill'))->toThrow(RuntimeException::class, $why);
    AiFormAction::assertNotCalled();
})->with([['off', 'disabled'], ['file', 'a file field'], ['nope', 'not a field of its items'], ['map', 'use targetSchema() or targetFactory()']]);

it('refuses a setting for something that is not a target', function (Closure $configure, string $message) {
    $page = wordForm(fn (): array => [TextInput::make('title'), wordsRepeater()], ['words' => []], fn (AiFormAction $action): AiFormAction => $configure($action->targetField('words')), $this->list->id);

    expect(fn () => $page->callAction('fill'))->toThrow(RuntimeException::class, $message);
})->with([
    [fn (AiFormAction $a) => $a->targetItems('word', RepeaterWrite::Append), "targetItems('word') is not for a target field"],
    [fn (AiFormAction $a) => $a->targetItemFields('title', ['x']), "targetItemFields('title') is not for a target field"],
    [fn (AiFormAction $a) => $a->targetHint('words.txet', 'x'), "can't fill [txet] of repeater [words]: not a field of its items"],
    [fn (AiFormAction $a) => $a->targetSchema('words.text', fn ($s) => $s->string())->targetFactory('words.text', TextFactory::class), '[words.text] has both'],
]);

// ── Writing ──────────────────────────────────────────────────────

it('adds the items after the records, shows them at once and deletes nothing on save', function (bool $inSection) {
    $page = wordForm(fn (): array => $inSection ? [Section::make('s')->schema([wordsRepeater()])] : [wordsRepeater()], ['words' => [
        ['text' => 'huis', 'answer' => 'h', 'kind' => 'n', 'category_id' => '1'],
        ['text' => 'lopen', 'answer' => null],
    ]], listId: $this->list->id)->callAction('fill')->assertHasNoErrors();

    $state = $page->get('data.words');

    expect(array_slice(array_keys($state), 0, 2))->toBe(['record-1', 'record-2'])
        ->and(array_column($state, 'text'))->toBe(['old1', 'old2', 'huis', 'lopen']);

    foreach (array_keys($state) as $key) {
        $page->assertSeeHtml("data.words.{$key}.text");
    }

    $page->call('save')->assertHasNoErrors();

    expect(Word::query()->orderBy('sort')->get(['id', 'text', 'kind', 'category_id', 'sort'])->toArray())->toBe([
        ['id' => 1, 'text' => 'old1', 'kind' => null, 'category_id' => null, 'sort' => 1],
        ['id' => 2, 'text' => 'old2', 'kind' => null, 'category_id' => null, 'sort' => 2],
        ['id' => 3, 'text' => 'huis', 'kind' => 'n', 'category_id' => 1, 'sort' => 3],
        // Left out by the AI: the field's default.
        ['id' => 4, 'text' => 'lopen', 'kind' => 'v', 'category_id' => null, 'sort' => 4],
    ]);
})->with([false, true]);

it('drops a blank item nobody touched, but not one that was typed in', function (bool $typed) {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text'), Select::make('kind')->options(['n' => 'N'])->default('n')])], ['words' => [['text' => 'huis']]]);
    $blank = array_key_first($page->get('data.words'));
    $typed && $page->set("data.words.{$blank}.text", 'mine');

    $page->callAction('fill');

    expect(array_column($page->get('data.words'), 'text'))->toBe($typed ? ['mine', 'huis'] : ['huis']);
})->with([false, true]);

it('fills a simple repeater', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->simple(TextInput::make('text'))], ['words' => ['huis', '', 'boom']])->callAction('fill');

    expect(askedItems()['items'])->toBe(['type' => 'string'])
        ->and(array_column($page->get('data.words'), 'text'))->toBe(['huis', 'boom']);
});

it('fills repeaters in repeaters, and saves their records', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->relationship()->schema([
        TextInput::make('text'),
        Repeater::make('examples')->relationship()->schema([TextInput::make('sentence')]),
    ])], ['words' => [
        ['text' => 'huis', 'examples' => [['sentence' => 'Een huis.'], ['sentence' => 'Het huis.']]],
        ['text' => 'boom'],
        ['text' => 'fiets', 'examples' => []],
    ]], listId: $this->list->id)->callAction('fill');

    expect(askedItems()['items']['properties']['examples']['items']['properties'])->toBe(['sentence' => ['type' => 'string']]);

    $page->call('save')->assertHasNoErrors();

    expect(Word::query()->pluck('text')->all())->toBe(['old1', 'old2', 'huis', 'boom', 'fiets'])
        ->and(WordExample::query()->where('word_id', 3)->pluck('sentence')->all())->toBe(['Een huis.', 'Het huis.']);
});

it('keeps to the maximum and says what did not fit', function () {
    $page = wordForm(fn (): array => [wordsRepeater()->maxItems(4)], ['words' => [['text' => 'a'], ['text' => 'b'], ['text' => 'c']]], listId: $this->list->id)
        ->callAction('fill')
        ->assertNotified("1 item did not fit in 'Words'.");

    expect(askedItems()['maxItems'])->toBe(2)
        ->and(array_column($page->get('data.words'), 'text'))->toBe(['old1', 'old2', 'a', 'b']);
});

it('does not call the AI for a repeater without room', function (Closure $limit) {
    $page = wordForm(fn (): array => [$limit(wordsRepeater())], ['words' => [['text' => 'a']]], listId: $this->list->id)
        ->callAction('fill')
        ->assertNotified("'Words' has no room for more items.");

    AiFormAction::assertNotCalled();
    expect($page->get('data.words'))->toHaveCount(2);
})->with(['full' => [fn (Repeater $r) => $r->maxItems(2)], 'not addable' => [fn (Repeater $r) => $r->addable(false)], 'not addable, with a maximum' => [fn (Repeater $r) => $r->addable(false)->maxItems(10)], 'disabled' => [fn (Repeater $r) => $r->disabled()]]);

it('leaves out a value it cannot convert and an item without any', function () {
    Exceptions::fake();
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text'), TextInput::make('answer')])], ['words' => [
        ['text' => 'huis', 'answer' => 'x'], ['text' => null, 'answer' => ''], [], 'nonsense',
    ]], fn (AiFormAction $action): AiFormAction => $action->targetField('words')
        ->targetSchema('words.answer', fn ($s) => $s->string(), fn () => throw new DomainException('no')))->callAction('fill');

    expect(array_values($page->get('data.words')))->toBe([['text' => 'huis', 'answer' => null]]);
    Exceptions::assertReported(DomainException::class);
});

it('counts an answer that is no list as not filled', function () {
    $page = wordForm(fn (): array => [wordsRepeater()], ['words' => 'huis, boom'], listId: $this->list->id)->callAction('fill');

    expect($page->get('data.words'))->toHaveCount(2);
});

it('does not ask to confirm an overwrite when the items stay', function () {
    wordForm(fn (): array => [wordsRepeater()], ['words' => []], listId: $this->list->id)
        ->mountAction('fill')->assertActionNotMounted();
});

// ── Replacing ────────────────────────────────────────────────────

it('replaces the records, after showing which go', function () {
    $page = wordForm(fn (): array => [wordsRepeater()], ['words' => [['text' => 'huis', 'kind' => 'n']]], fn (AiFormAction $action): AiFormAction => $action
        ->targetField('words')->targetItems('words', RepeaterWrite::Replace)->withPreview(), $this->list->id)->callAction('fill');

    expect($page->get('solarisPreviewData.displays.words.display'))
        ->toContain('2 existing items will be deleted when you save the form:')->toContain('old1 · old1')->toContain('huis')
        ->and(array_keys($page->get('data.words')))->toBe(['record-1', 'record-2']);

    $page->call('solarisAcceptPreview')->call('save')->assertHasNoErrors();

    expect(Word::query()->pluck('text')->all())->toBe(['huis']);
});

it('only replaces records with a preview', function () {
    $page = wordForm(fn (): array => [wordsRepeater()], ['words' => []], fn (AiFormAction $action): AiFormAction => $action
        ->targetField('words')->targetItems('words', RepeaterWrite::Replace), $this->list->id);

    expect(fn () => $page->callAction('fill'))->toThrow(RuntimeException::class, 'Add ->withPreview()');
});

it('replaces items that are no records without one, also in a full list', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text')])->maxItems(1)], ['words' => [['text' => 'huis']]], fn (AiFormAction $action): AiFormAction => $action
        ->targetField('words')->targetItems('words', RepeaterWrite::Replace));
    $page->set('data.words.'.array_key_first($page->get('data.words')).'.text', 'mine')->callAction('fill');

    expect(array_column($page->get('data.words'), 'text'))->toBe(['huis']);
});

it('does not replace items the user may not delete, and says so', function () {
    $page = wordForm(fn (): array => [wordsRepeater()->deletable(false)], ['words' => []], fn (AiFormAction $action): AiFormAction => $action
        ->targetField('words')->targetItems('words', RepeaterWrite::Replace)->withPreview(), $this->list->id);

    $page->callAction('fill')->assertNotified("The items of 'Words' can't be replaced: you may not delete them.");
    AiFormAction::assertNotCalled();
});

it('never writes to the repeater itself as one value', function (Closure $configure) {
    $page = wordForm(fn (): array => [wordsRepeater()], ['words' => []], fn (AiFormAction $action): AiFormAction => $configure($action->targetField('words')), $this->list->id);

    expect(fn () => $page->callAction('fill'))->toThrow(InvalidArgumentException::class, '[words] is a repeater');
})->with([
    [fn (AiFormAction $a) => $a->targetSchema('words', fn ($s) => $s->array())],
    [fn (AiFormAction $a) => $a->targetFactory('words', TextFactory::class)],
]);

it('keeps the items when the AI finds none', function (bool $replace) {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text')])], ['words' => [['text' => null]]], fn (AiFormAction $action): AiFormAction => $action
        ->targetField('words')->targetItems('words', $replace ? RepeaterWrite::Replace : RepeaterWrite::Append));
    $page->set('data.words.'.array_key_first($page->get('data.words')).'.text', 'mine')
        ->callAction('fill')->assertNotified("The AI found nothing to fill or change in 'Words'.");

    expect(array_column($page->get('data.words'), 'text'))->toBe(['mine']);
})->with([true, false]);

it('guards the items of a dictation target too', function () {
    RepeaterFormComponent::$fields = fn (): array => [wordsRepeater()];
    RepeaterFormComponent::$configure = fn (AiFormAction $action): AiFormAction => $action;
    $page = Livewire::test(RepeaterFormComponent::class, ['listId' => $this->list->id])->instance();

    $dictation = DictationFieldAction::make()->livewire($page)->prompt('List them.')->targetField('words')->targetItems('words', RepeaterWrite::Replace);

    expect(fn () => (new ReflectionMethod($dictation, 'processTranscript'))->invoke($dictation, 'huis, boom'))->toThrow(RuntimeException::class, 'Add ->withPreview()');
});

// ── The right repeater ───────────────────────────────────────────

it('fills the repeater of the item the action is in', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([
        TextInput::make('text')->suffixAction(AiFormAction::make('inItem')->prompt('Examples.')->targetField('examples')),
        Repeater::make('examples')->defaultItems(0)->schema([TextInput::make('sentence')]),
    ])], ['examples' => [['sentence' => 'Een zin.']]]);
    $page->set('data.words', ['a' => ['text' => 'a', 'examples' => []], 'b' => ['text' => 'b', 'examples' => []]])
        ->callAction(TestAction::make('inItem')->schemaComponent('words.b.text'));

    expect($page->get('data.words.a.examples'))->toBe([])
        ->and(array_column($page->get('data.words.b.examples'), 'sentence'))->toBe(['Een zin.']);
});

it('fills the repeater of the form, not one of the same name in an item', function () {
    $page = wordForm(fn (): array => [
        Repeater::make('words')->schema([TextInput::make('text'), Repeater::make('examples')->defaultItems(0)->schema([TextInput::make('sentence')])]),
        Repeater::make('examples')->defaultItems(0)->schema([TextInput::make('sentence')]),
    ], ['examples' => [['sentence' => 'x']]], fn (AiFormAction $action): AiFormAction => $action->targetField('examples'))->callAction('fill');

    expect($page->get('data.examples'))->toHaveCount(1)
        ->and(array_values($page->get('data.words'))[0]['examples'])->toBe([]);
});

it('gives every item a key of its own, also when the app makes them from the count', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->defaultItems(0)->schema([TextInput::make('text')])
        ->generateUuidUsing(fn (Repeater $component): string => 'item-'.count($component->getRawState() ?? []))], ['words' => [['text' => 'a'], ['text' => 'b'], ['text' => 'c']]])->callAction('fill');

    expect(array_map(fn (array $item): string => $item['text'], $page->get('data.words')))->toBe(['item-0' => 'a', 'item-1' => 'b', 'item-2' => 'c']);
});

// ── Preview ──────────────────────────────────────────────────────

it('shows the new items in the preview, every value as text', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([
        TextInput::make('text')->label('Word'), RichEditor::make('note'), Select::make('kind')->options(['n' => 'Noun']),
        Repeater::make('examples')->schema([TextInput::make('sentence')]),
    ])], ['words' => [['text' => '<img src=x onerror=alert(1)>', 'note' => '<p>Bold <strong>note</strong></p>', 'kind' => 'n', 'examples' => [['sentence' => '<script>x</script>']]]]],
        fn (AiFormAction $action): AiFormAction => $action->targetField('words')->withPreview())->callAction('fill');

    expect($page->get('solarisPreviewData.displays.words.display'))
        ->toMatch('~<th[^>]*>Word</th>~')->toContain('&lt;img src=x onerror=alert(1)&gt;')->toContain('Noun')->toContain('note')
        ->toContain('&lt;script&gt;x&lt;/script&gt;')
        ->not->toContain('<img')->not->toContain('<script')->not->toContain('<strong>note');
});

it('adds once after a comment, to the form as it is on accept', function () {
    AiFormActionFake::reset();
    $page = wordForm(fn (): array => [wordsRepeater()], ['words' => [['text' => 'earliest']]], fn (AiFormAction $action): AiFormAction => $action
        ->targetField('words')->conversational(), $this->list->id);
    AiFormActionFake::getInstance()->fakeRefinement(['words' => [['text' => 'second'], ['text' => 'third']]]);

    $page->callAction('fill')->call('solarisRefinePreview', 'Other words');
    expect($page->get('solarisPreviewData.displays.words.display'))->toContain('2 existing items stay.')->toContain('second')->not->toContain('earliest');

    $page->set('data.words.record-1.text', 'edited meanwhile')->call('solarisAcceptPreview');

    expect(array_column($page->get('data.words'), 'text'))->toBe(['edited meanwhile', 'old2', 'second', 'third']);
});

// ── Your own schema or factory ───────────────────────────────────

it('fills a field without a factory by the schema the action gives', function () {
    $page = wordForm(fn (): array => [KeyValue::make('meta'), Repeater::make('words')->schema([TextInput::make('text'), KeyValue::make('place')])],
        ['meta' => ['a' => '<b>1</b>'], 'words' => [['text' => 'huis', 'place' => ['lat' => '<b>51</b>']]]],
        fn (AiFormAction $action): AiFormAction => $action->targetFields(['meta', 'words'])
            ->targetSchema('meta', fn ($s) => $s->object(['a' => $s->string()->required()]))
            ->targetSchema('words.place', fn ($s) => $s->object(['lat' => $s->string()->required()])->description('Where'), fn (array $value): array => [...$value, 'zoom' => '12'])
            ->targetHint('words.place', 'In Belgium.')
            ->sanitize(fn (string $value): string => strip_tags($value)))->callAction('fill');

    expect(askedItems()['items']['properties']['place'])->toMatchArray(['description' => 'Where In Belgium.', 'type' => 'object'])
        ->and(array_values($page->get('data.words')))->toBe([['text' => 'huis', 'place' => [['key' => 'lat', 'value' => '51'], ['key' => 'zoom', 'value' => '12']]]])
        ->and($page->get('data.meta'))->toBe([['key' => 'a', 'value' => '1']]);
});

it('uses the factory the action gives, also an anonymous one', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text'), TextInput::make('answer')])],
        ['words' => [['text' => 'huis', 'answer' => 'x']]],
        fn (AiFormAction $action): AiFormAction => $action->targetField('words')->withPreview()
            ->targetFactory('words.text', TextFactory::class)
            ->targetFactory('words.answer', fn (Component $component) => new class($component) extends ComponentFactory
            {
                public function responseSchema(JsonSchemaTypeFactory $schema): Type
                {
                    return $schema->string()->description('Anonymous')->required();
                }

                public function toFormValue(mixed $aiValue): mixed
                {
                    return strtoupper($aiValue);
                }

                public function toPromptContext(mixed $formValue): mixed
                {
                    return $formValue;
                }

                public function toPreviewDisplay(mixed $formValue): array
                {
                    return ['display' => "own {$formValue}", 'type' => 'text'];
                }
            }))->callAction('fill');

    expect(askedItems()['items']['properties']['answer']['description'])->toBe('Anonymous')
        ->and($page->get('solarisPreviewData.displays.words.display'))->toContain('own X');

    $page->call('solarisAcceptPreview');
    expect(array_values($page->get('data.words')))->toBe([['text' => 'huis', 'answer' => 'X']]);
});

it('refuses a factory that is none', function () {
    expect(fn () => AiFormAction::make('x')->targetFactory('words', WordList::class))->toThrow(InvalidArgumentException::class, 'is not a');

    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text')])], [], fn (AiFormAction $action): AiFormAction => $action->targetField('words')->targetFactory('words.text', fn () => 'x'));
    expect(fn () => $page->callAction('fill'))->toThrow(InvalidArgumentException::class, 'got string');
});

// ── Around it ────────────────────────────────────────────────────

it('sanitizes the fields of the items, each with the nearest sanitizer', function () {
    $page = wordForm(fn (): array => [Repeater::make('words')->schema([TextInput::make('text'), TextInput::make('answer'), Repeater::make('examples')->schema([TextInput::make('sentence')])])],
        ['words' => [['text' => 'a', 'answer' => 'b', 'examples' => [['sentence' => 'c']]]]],
        fn (AiFormAction $action): AiFormAction => $action->targetField('words')
            ->sanitize(fn (string $v): string => $v.'-default')
            ->sanitizeField('words.answer', fn (string $v): string => $v.'-answer')
            ->sanitizeField('words.examples', fn (string $v): string => $v.'-examples'))->callAction('fill');

    $item = array_values($page->get('data.words'))[0];

    expect($item['text'])->toBe('a-default')->and($item['answer'])->toBe('b-answer')
        ->and(array_column($item['examples'], 'sentence'))->toBe(['c-examples']);
});

it('works with field metadata and a selectable preview', function () {
    $page = wordForm(fn (): array => [TextInput::make('title'), wordsRepeater()], [
        'title' => ['value' => 'T', 'evidence' => 'verbatim'], 'words' => ['value' => [['text' => 'huis']], 'evidence' => 'derived'],
    ], fn (AiFormAction $action): AiFormAction => $action->targetFields(['title', 'words'])->fieldMetadata()->annotateFields()->withSelectablePreview(), $this->list->id)->callAction('fill');

    $page->set('solarisPreviewSelected', ['words'])->call('solarisAcceptPreview');

    expect($page->get('data.title'))->toBe('Dictation')
        ->and(array_column($page->get('data.words'), 'text'))->toBe(['old1', 'old2', 'huis'])
        ->and(array_keys($page->get('solarisFieldAnnotations')))->toBe(['data.words']);
});

it('gives the items of a source repeater with their labels, without keys and ids', function () {
    wordForm(fn (): array => [TextInput::make('title'), wordsRepeater()], ['title' => 'T'], fn (AiFormAction $action): AiFormAction => $action
        ->sourceFields(['words'])->targetField('title'), $this->list->id)->callAction('fill');

    AiFormAction::assertCalledWith(fn (array $sourceData) => expect($sourceData['words'])->toBe([['Text' => 'old1', 'Answer' => 'old1'], ['Text' => 'old2', 'Answer' => 'old2']]));
});

it('gives every field the user sees of a source repeater, also those the AI cannot fill', function () {
    Word::query()->whereKey(1)->update(['kind' => '2027-01-01']);
    wordForm(fn (): array => [TextInput::make('title'), Repeater::make('words')->relationship()->disabled()->schema([
        TextInput::make('text'), DatePicker::make('kind')->label('Since'), Hidden::make('sort'),
        TextInput::make('answer')->visible(fn (Get $get): bool => $get('text') === 'old2'),
    ])], ['title' => 'T'], fn (AiFormAction $action): AiFormAction => $action->sourceFields(['words'])->targetField('title'), $this->list->id)->callAction('fill');

    AiFormAction::assertCalledWith(fn (array $sourceData) => expect($sourceData['words'])->toBe([['Text' => 'old1', 'Since' => '2027-01-01'], ['Text' => 'old2', 'Answer' => 'old2']]));
});

it('keeps what the user does not see of a source repeater away from the AI', function (array $blocks) {
    $page = wordForm(fn (): array => [TextInput::make('title'), Repeater::make('words')->schema([
        TextInput::make('text'), TextInput::make('pin')->password(), Hidden::make('token'), KeyValue::make('meta'),
        Section::make('Admin')->visible(false)->schema([TextInput::make('note')]),
        Repeater::make('examples')->schema([TextInput::make('sentence'), TextInput::make('inner')->hidden()]),
        Builder::make('blocks')->blocks([Block::make('quote')->schema([TextInput::make('quote'), Hidden::make('blockToken')])]),
    ])], ['title' => 'T'], fn (AiFormAction $action): AiFormAction => $action->sourceFields(['words'])->targetField('title'));
    $page->set('data.words', ['a' => [
        'text' => 'huis', 'pin' => 'SECRET', 'token' => 'SECRET', 'note' => 'SECRET', 'meta' => [['key' => 'k', 'value' => 'v']],
        'examples' => ['x' => ['sentence' => 'Een huis.', 'inner' => 'SECRET']],
        'blocks' => $blocks,
    ]])->callAction('fill');

    AiFormAction::assertCalledWith(fn (array $sourceData) => expect($sourceData['words'])->toBe([['Text' => 'huis', 'Meta' => [['key' => 'k', 'value' => 'v']], 'Examples' => [['Sentence' => 'Een huis.']]]]));
})->with([
    'a block' => [['y' => ['type' => 'quote', 'data' => ['quote' => 'q', 'blockToken' => 'SECRET']]]],
    'a block type that is gone' => [['y' => ['type' => 'gone', 'data' => ['blockToken' => 'SECRET']]]],
]);

it('does not show the questions again below the preview', function () {
    $page = wordForm(fn (): array => [wordsRepeater()], ['words' => [['text' => 'huis']]], fn (AiFormAction $action): AiFormAction => $action->targetField('words')->withPreview()
        ->userInput(UserInput::make()->fields([TextInput::make('topic')->label('About what?')])), $this->list->id)
        ->mountAction('fill')->assertMountedActionModalSee('About what?')
        ->set('mountedActions.0.data.topic', 'x')->callMountedAction();

    $page->assertMountedActionModalSee('huis')->assertMountedActionModalDontSee('About what?');
    expect($page->get('mountedActions.0.data.topic'))->toBe('x');
});
