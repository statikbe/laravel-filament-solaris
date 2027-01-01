<?php

use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Events\PromptingAgent;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RepeaterFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\Word;
use Statikbe\FilamentSolaris\Tests\Fixtures\WordCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\WordExample;
use Statikbe\FilamentSolaris\Tests\Fixtures\WordList;

/* Spec 74: an AiFormAction changes the items a repeater has. */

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
        $table->integer('sort')->default(0);
    });
    Schema::create('word_examples', function ($table) {
        $table->id();
        $table->foreignId('word_id');
        $table->string('sentence');
    });

    Event::listen(PromptingAgent::class, function (PromptingAgent $event): void {
        $this->asked = (new ObjectType($event->prompt->agent->schema(new JsonSchemaTypeFactory)))->toArray()['properties']['words'] ?? null;
        $this->prompted = $event->prompt->prompt;
    });

    $this->list = WordList::create(['title' => 'Dictation']);
    $this->list->words()->createMany([
        ['text' => 'hius', 'answer' => 'h', 'kind' => 'n', 'sort' => 1],
        ['text' => 'boom', 'answer' => 'b', 'kind' => 'n', 'sort' => 2],
        ['text' => 'lopen', 'answer' => null, 'kind' => 'v', 'sort' => 3],
    ]);
});

afterEach(function () {
    foreach (['word_lists', 'words', 'word_examples'] as $table) {
        Schema::dropIfExists($table);
    }
});

/** @param  array<mixed>|null  $fields  of an item */
function updateForm(array $answer, ?array $fields = null, ?Closure $configure = null, RepeaterWrite $write = RepeaterWrite::Update, ?Closure $repeater = null, array $refined = []): Testable
{
    AiFormActionFake::reset();
    AiFormAction::fake(['words' => $answer])->fakeRefinement(['words' => $refined]);
    RepeaterFormComponent::$fields = fn (): array => [($repeater ?? fn (Repeater $r): Repeater => $r)(Repeater::make('words')->relationship()->orderColumn('sort')->schema($fields ?? [
        Section::make('Word')->schema([TextInput::make('text')->required(), TextInput::make('answer')]),
        Select::make('kind')->options(['n' => 'Noun', 'v' => 'Verb']),
    ]))];
    RepeaterFormComponent::$configure = fn (AiFormAction $action): AiFormAction => ($configure ?? fn ($a) => $a)($action->targetField('words')->targetItems('words', $write));

    return Livewire::test(RepeaterFormComponent::class, ['listId' => test()->list->id]);
}

/** The items as the AI got them. */
function shownItems(): array
{
    preg_match('/^\[\{.*\}\]$/m', test()->prompted, $json);

    return json_decode($json[0], true);
}

function words(): array
{
    return Word::query()->orderBy('sort')->get(['id', 'text', 'answer', 'kind'])->map(fn (Word $word): array => array_values($word->toArray()))->all();
}

// ── Asking ───────────────────────────────────────────────────────

it('gives the AI the items by number, without their ids, and asks for the changed ones', function () {
    updateForm([['_number' => 1, 'text' => 'huis']])->callAction('fill');

    expect(shownItems())->toBe([
        ['_number' => 1, 'text' => 'hius', 'answer' => 'h', 'kind' => 'n'],
        ['_number' => 2, 'text' => 'boom', 'answer' => 'b', 'kind' => 'n'],
        ['_number' => 3, 'text' => 'lopen', 'answer' => null, 'kind' => 'v'],
    ])
        ->and(test()->prompted)->not->toContain('record-')
        ->and(test()->asked['items']['required'])->toBe(['_number'])
        ->and(test()->asked['items']['properties']['text']['type'])->toBe('string')
        ->and(test()->asked['items']['properties']['answer']['type'])->toBe(['string', 'null'])
        // Not an enum with a null in it: Anthropic refuses that.
        ->and(test()->asked['items']['properties']['kind'])->not->toHaveKey('enum')
        ->and(json_encode(test()->asked['items']['properties']['kind']))->toContain('null')->toContain('Noun');
});

it('shows the fields the AI may not change as context, but not what the user does not see', function () {
    updateForm([['_number' => 1, 'answer' => 'x', 'text' => 'hacked']], [
        TextInput::make('text'),
        TextInput::make('answer'),
        TextInput::make('kind')->password(),
        TextInput::make('sort')->hidden(),
    ], fn (AiFormAction $action): AiFormAction => $action->targetItemFields('words', ['answer']))->callAction('fill')->call('save');

    expect(shownItems()[0])->toBe(['_number' => 1, 'answer' => 'h', '_read_only' => ['Text' => 'hius']])
        ->and(array_keys(test()->asked['items']['properties']))->toBe(['_number', 'answer'])
        ->and(words()[0])->toBe([1, 'hius', 'x', 'n']);
});

it('asks for every field with a strict schema, where null still empties one', function () {
    updateForm([['_number' => 2, 'text' => 'boom', 'answer' => null, 'kind' => 'n']], configure: fn (AiFormAction $action): AiFormAction => $action->strictSchema())
        ->callAction('fill')->assertNotified("1 item changed in 'Words'.")->call('save');

    expect(test()->asked['items']['required'])->toBe(['_number', 'text', 'answer', 'kind'])
        ->and(test()->prompted)->toContain('repeat the value of a field you don\'t change')
        ->and(words()[1])->toBe([2, 'boom', null, 'n']);
});

it('does not call the AI without items to change', function (Closure $repeater, string $message) {
    updateForm([], repeater: $repeater)->callAction('fill')->assertNotified($message);

    AiFormAction::assertNotCalled();
})->with([
    'disabled' => [fn (Repeater $r) => $r->disabled(), "The items of 'Words' can't be changed now."],
    'only a blank one' => [fn (Repeater $r) => Repeater::make('words')->schema([TextInput::make('text')]), "'Words' has no items to change."],
]);

// ── Changing ─────────────────────────────────────────────────────

it('changes only what the AI changed, on the same records', function () {
    updateForm([['_number' => 1, 'text' => 'huis'], ['_number' => '3', 'answer' => 'l', 'kind' => 'v']])
        ->callAction('fill')->assertHasNoErrors()->assertNotified("2 items changed in 'Words'.")
        ->call('save')->assertHasNoErrors();

    expect(words())->toBe([[1, 'huis', 'h', 'n'], [2, 'boom', 'b', 'n'], [3, 'lopen', 'l', 'v']]);
});

it('ignores what is not a change of an item there is', function (array $answer) {
    updateForm([$answer, ['_number' => 2, 'text' => 'bomen']])->callAction('fill')->call('save');

    expect(words())->toBe([[1, 'hius', 'h', 'n'], [2, 'bomen', 'b', 'n'], [3, 'lopen', null, 'v']]);
})->with([
    'an unknown number' => [['_number' => 9, 'text' => 'x']],
    'zero' => [['_number' => 0, 'text' => 'x']],
    'no number' => [['text' => 'new']],
    'the same values' => [['_number' => 1, 'text' => 'hius', 'answer' => 'h']],
    'an empty required field' => [['_number' => 1, 'text' => null]],
    'an unknown field' => [['_number' => 1, 'id' => 7, 'sort' => 99]],
]);

it('takes the first of two with the same number', function () {
    updateForm([['_number' => 1, 'text' => 'huis'], ['_number' => 1, 'text' => 'hut']])->callAction('fill')->call('save');

    expect(words()[0][1])->toBe('huis');
});

it('says that there was nothing to change', function () {
    updateForm([['_number' => 1, 'text' => 'hius']])->callAction('fill')->assertNotified("The AI found nothing to fill or change in 'Words'.");

    expect(words()[0][1])->toBe('hius');
});

it('leaves a field alone that is hidden or disabled in that item', function () {
    updateForm([['_number' => 1, 'answer' => 'x'], ['_number' => 3, 'answer' => 'y']], [
        TextInput::make('text'),
        TextInput::make('kind'),
        TextInput::make('answer')->disabled(fn (Get $get): bool => $get('kind') === 'n')->dehydrated(),
    ])->callAction('fill')->call('save');

    expect(shownItems()[0])->toBe(['_number' => 1, 'text' => 'hius', 'kind' => 'n', '_read_only' => ['Answer' => 'h']])
        ->and(array_column(words(), 2))->toBe(['h', 'b', 'y']);
});

it('adds items as well when it may', function () {
    updateForm([['_number' => 1, 'text' => 'huis'], ['text' => 'fiets', 'kind' => 'n'], ['_number' => null, 'text' => 'kat']], write: RepeaterWrite::UpdateAndAppend)
        ->callAction('fill')->assertNotified("1 item changed in 'Words'.")->call('save')->assertHasNoErrors();

    expect(test()->asked['items'])->not->toHaveKey('required')
        ->and(words())->toBe([[1, 'huis', 'h', 'n'], [2, 'boom', 'b', 'n'], [3, 'lopen', null, 'v'], [4, 'fiets', null, 'n'], [5, 'kat', null, null]]);
});

it('still changes items when there is no room for new ones', function (Closure $limit) {
    $page = updateForm([['_number' => 1, 'text' => 'huis'], ['text' => 'fiets'], ['text' => 'kat']], write: RepeaterWrite::UpdateAndAppend, repeater: $limit)
        ->callAction('fill')->assertNotified("2 items did not fit in 'Words'.");

    expect(array_column($page->get('data.words'), 'text'))->toBe(['huis', 'boom', 'lopen']);
})->with([[fn (Repeater $r) => $r->maxItems(3)], [fn (Repeater $r) => $r->addable(false)]]);

it('adds to a list without items when it may', function () {
    $page = updateForm([['text' => 'fiets']], write: RepeaterWrite::UpdateAndAppend, repeater: fn () => Repeater::make('words')->schema([TextInput::make('text')]))->callAction('fill');

    expect(array_column($page->get('data.words'), 'text'))->toBe(['fiets']);
});

it('changes a simple repeater', function () {
    $page = updateForm([['_number' => 2, 'value' => 'boom'], ['value' => 'kat']], write: RepeaterWrite::UpdateAndAppend, repeater: fn () => Repeater::make('words')->simple(TextInput::make('text')))
        ->set('data.words', ['a' => ['text' => 'huis'], 'b' => ['text' => 'bom']])->callAction('fill');

    expect(shownItems())->toBe([['_number' => 1, 'value' => 'huis'], ['_number' => 2, 'value' => 'bom']])
        ->and(array_column($page->get('data.words'), 'text'))->toBe(['huis', 'boom', 'kat']);
});

it('keeps the formatting of a rich text, and sees no change in the same one', function () {
    $page = updateForm([['_number' => 1, 'text' => '<p>een <strong>huis</strong></p>'], ['_number' => 2, 'text' => '<p>een <strong>boom</strong></p>']],
        repeater: fn () => Repeater::make('words')->schema([RichEditor::make('text')]))
        ->fillForm(['words' => ['a' => ['text' => '<p>een <strong>hius</strong></p>'], 'b' => ['text' => '<p>een <strong>boom</strong></p>']]])
        ->callAction('fill')->assertNotified("1 item changed in 'Words'.");

    expect(shownItems()[0]['text'])->toBe('<p>een <strong>hius</strong></p>')
        ->and(json_encode(array_values($page->get('data.words'))[0]))->toContain('"text":"huis"')->toContain('bold');
});

it('turns a toggle off, and sees no change in one that stays', function () {
    $page = updateForm([['_number' => 1, 'easy' => false], ['_number' => 2, 'easy' => true]], repeater: fn () => Repeater::make('words')->schema([TextInput::make('text'), Toggle::make('easy')]))
        ->set('data.words', ['a' => ['text' => 'a', 'easy' => true], 'b' => ['text' => 'b', 'easy' => true]])
        ->callAction('fill')->assertNotified("1 item changed in 'Words'.");

    expect(array_column($page->get('data.words'), 'easy'))->toBe([false, true]);
});

it('sanitizes changed and added values, each by its own path', function () {
    $page = updateForm([['_number' => 1, 'text' => 'huis', 'answer' => 'x'], ['text' => 'kat']], configure: fn (AiFormAction $action): AiFormAction => $action
        ->sanitizeField('words.text', fn (string $value): string => strtoupper($value)), write: RepeaterWrite::UpdateAndAppend)->callAction('fill');

    expect(array_column($page->get('data.words'), 'text'))->toBe(['HUIS', 'boom', 'lopen', 'KAT'])
        ->and($page->get('data.words.record-1.answer'))->toBe('x');
});

// ── Each item by its own rules ───────────────────────────────────

/** A list without records: these items, and the AI's answer on them. Returns the items after it. */
function changeItems(array $fields, array $items, array $answer, ?Closure $configure = null, RepeaterWrite $write = RepeaterWrite::Update, ?Closure $repeater = null): array
{
    $page = updateForm($answer, configure: $configure, write: $write, repeater: fn () => ($repeater ?? fn (Repeater $r): Repeater => $r)(Repeater::make('words')->schema($fields)))
        ->fillForm(['words' => $items])->callAction('fill')->assertHasNoErrors();

    return array_values($page->get('data.words'));
}

it('keeps an option that is gone when the AI repeats it', function (Field $field, mixed $state, mixed $answer, mixed $after, bool $strict) {
    expect(changeItems([TextInput::make('text'), $field], ['a' => ['text' => 'hius', 'kind' => $state]], [['_number' => 1, 'text' => 'huis', 'kind' => $answer]], fn (AiFormAction $action): AiFormAction => $action->strictSchema($strict)))
        ->toBe([['text' => 'huis', 'kind' => $after]])
        // Strict: it has to be possible to repeat it.
        ->and(json_encode(test()->asked['items']['properties']['kind']))->toContain('old');
})->with([
    'a list' => [fn () => CheckboxList::make('kind')->options(['a' => 'A', 'b' => 'B']), ['a', 'old'], ['a', 'old'], ['a', 'old']],
    'a list with one more' => [fn () => Select::make('kind')->multiple()->options(['a' => 'A', 'b' => 'B']), ['a', 'old'], ['a', 'old', 'b'], ['a', 'b', 'old']],
    'a list with one less' => [fn () => Select::make('kind')->multiple()->options(['a' => 'A', 'b' => 'B']), ['a', 'old'], ['old'], ['old']],
    // `old` is in the label of another option, which it would be taken for.
    'a select' => [fn () => Select::make('kind')->options(['g' => 'Gold']), 'old', 'old', 'old'],
])->with([true, false]);

it('does not take one number for another in a list of options', function () {
    expect(changeItems([CheckboxList::make('kind')->options(['7' => 'Seven'])], ['a' => ['kind' => ['007']]], [['_number' => 1, 'kind' => ['7']]]))->toBe([['kind' => ['7']]]);
});

it('gives the options of the item itself, and refuses those of another', function (string $answer, string $after) {
    $items = changeItems([
        TextInput::make('kind'),
        Select::make('text')->options(fn (Get $get): array => $get('kind') === 'n' ? ['de' => 'De', 'het' => 'Het'] : ['inf' => 'Infinitive']),
    ], ['a' => ['kind' => 'n', 'text' => 'de'], 'b' => ['kind' => 'v', 'text' => 'inf']], [['_number' => 1, 'text' => $answer]]);

    expect($items[0]['text'])->toBe($after)
        ->and(shownItems()[0]['_options']['text'])->toContain('het (Het)')
        ->and(shownItems()[1])->not->toHaveKey('_options')
        ->and(json_encode(test()->asked['items']['properties']['text']))->toContain('inf')->toContain('het');
})->with([['het', 'het'], ['inf', 'de']]);

it('goes by what is required and visible in the item', function () {
    $fields = [
        TextInput::make('kind'),
        TextInput::make('text')->required(fn (Get $get): bool => $get('kind') === 'n'),
        TextInput::make('answer')->visible(fn (Get $get): bool => $get('kind') === 'n'),
    ];

    expect(changeItems($fields, ['a' => ['kind' => 'n', 'text' => 'x', 'answer' => 'h'], 'b' => ['kind' => 'v', 'text' => 'y', 'answer' => 'secret']], [
        ['_number' => 1, 'text' => null, 'answer' => 'new'], ['_number' => 2, 'text' => null, 'answer' => 'new'],
    ], fn (AiFormAction $action): AiFormAction => $action->targetItemFields('words', ['text', 'answer'])))->toBe([
        ['kind' => 'n', 'text' => 'x', 'answer' => 'new'], ['kind' => 'v', 'text' => null, 'answer' => 'secret'],
    ])->and(test()->prompted)->not->toContain('secret');
});

it('leaves a disabled field alone that has a schema of its own', function () {
    expect(changeItems([TextInput::make('kind'), TextInput::make('text')->disabled(fn (Get $get): bool => $get('kind') === 'n')->dehydrated()],
        ['a' => ['kind' => 'n', 'text' => 'locked'], 'b' => ['kind' => 'v', 'text' => 'open']],
        [['_number' => 1, 'text' => 'x'], ['_number' => 2, 'text' => 'x']],
        fn (AiFormAction $action): AiFormAction => $action->targetSchema('words.text', fn ($schema) => $schema->string())))
        ->toBe([['kind' => 'n', 'text' => 'locked'], ['kind' => 'v', 'text' => 'x']]);
});

it('fills a field of a new item only when it can be filled there', function () {
    $fields = [
        TextInput::make('text')->disabled(fn (Get $get): bool => $get('kind') !== 'n')->dehydrated(),
        TextInput::make('kind'),
    ];

    expect(changeItems($fields, ['a' => ['text' => 'x', 'kind' => 'n']], [['text' => 'yes', 'kind' => 'n'], ['text' => 'no', 'kind' => 'v']], write: RepeaterWrite::UpdateAndAppend))
        ->toBe([['text' => 'x', 'kind' => 'n'], ['text' => 'yes', 'kind' => 'n'], ['text' => null, 'kind' => 'v']]);
});

it('keeps an item that it empties while it adds another', function () {
    expect(changeItems([TextInput::make('text')], ['a' => ['text' => 'one'], 'b' => ['text' => 'two']], [['_number' => 1, 'text' => null], ['text' => 'new']], write: RepeaterWrite::UpdateAndAppend))
        ->toBe([['text' => null], ['text' => 'two'], ['text' => 'new']]);
});

it('writes a field that another change disables, and does not blame the user', function () {
    $items = changeItems([TextInput::make('kind'), TextInput::make('text')->disabled(fn (Get $get): bool => $get('kind') === 'v')->dehydrated()],
        ['a' => ['kind' => 'n', 'text' => 'x']], [['_number' => 1, 'kind' => 'v', 'text' => 'y']]);

    expect($items)->toBe([['kind' => 'v', 'text' => 'y']]);
});

it('sees no change in a value that is sanitized back to what it was', function () {
    updateForm([['_number' => 1, 'text' => '<b>hius</b>']], configure: fn (AiFormAction $action): AiFormAction => $action->sanitize(fn (mixed $value): string => strip_tags((string) $value)))
        ->callAction('fill')->assertNotified("The AI found nothing to fill or change in 'Words'.");
});

it('calls the hook of the repeater once, also when nothing can be added', function (Closure $limit) {
    $calls = 0;
    changeItems([TextInput::make('text')], ['a' => ['text' => 'one']], [['_number' => 1, 'text' => 'uno'], ['text' => 'new']], write: RepeaterWrite::UpdateAndAppend,
        repeater: function (Repeater $repeater) use (&$calls, $limit): Repeater {
            return $limit($repeater)->afterStateUpdated(function () use (&$calls): void {
                $calls++;
            });
        });

    // And once by fillForm().
    expect($calls)->toBe(2);
})->with([[fn (Repeater $r) => $r], [fn (Repeater $r) => $r->addable(false)], [fn (Repeater $r) => $r->maxItems(1)]]);

it('shows two read-only fields with the same label', function () {
    changeItems([TextInput::make('text'), TextInput::make('a')->label('Note')->disabled(), TextInput::make('b')->label('Note')->disabled()], ['x' => ['text' => 't', 'a' => 'A', 'b' => 'B']], []);

    expect(shownItems()[0]['_read_only'])->toBe(['Note' => 'A', 'Note (b)' => 'B']);
});

it('loads related options once for all items', function () {
    Schema::create('word_categories', function ($table) {
        $table->id();
        $table->string('name');
    });
    Schema::table('words', fn ($table) => $table->foreignId('category_id')->nullable());
    WordCategory::create(['name' => 'Noun']);
    Word::query()->insert(array_fill(0, 30, ['list_id' => $this->list->id, 'text' => 'x', 'category_id' => 1]));
    $page = updateForm([['_number' => 1, 'text' => 'huis']], [TextInput::make('text'), Select::make('category_id')->relationship('category', 'name')->searchable()->preload()]);
    $queries = 0;
    DB::listen(function ($query) use (&$queries): void {
        $queries += (int) str_contains($query->sql, 'limit 10000');
    });
    $page->callAction('fill');

    expect($queries)->toBe(1);
});

// ── Lists in items ───────────────────────────────────────────────

/** @return array<mixed> */
function wordWithExamples(): array
{
    foreach ([[1, 'Een hius.'], [1, 'Het huis.'], [2, 'Een boom.']] as [$word, $sentence]) {
        WordExample::create(['word_id' => $word, 'sentence' => $sentence]);
    }

    return [TextInput::make('text'), Repeater::make('examples')->relationship()->defaultItems(0)->schema([TextInput::make('sentence')])];
}

it('changes the items of a list in an item by their own numbers', function (bool $adds) {
    updateForm([
        ['_number' => 1, 'examples' => [['_number' => 1, 'sentence' => 'Een huis.'], ['sentence' => 'Nieuw.']]],
        ['_number' => 3, 'examples' => [['_number' => 1, 'sentence' => 'Unknown.']]],
    ], wordWithExamples(), write: $adds ? RepeaterWrite::UpdateAndAppend : RepeaterWrite::Update)->callAction('fill')->call('save')->assertHasNoErrors();

    expect(test()->prompted)->toContain($adds ? 'You can add items to `words.examples`' : "You can't add items to `words.examples`")
        ->and(shownItems()[0]['examples'])->toBe([['_number' => 1, 'sentence' => 'Een hius.'], ['_number' => 2, 'sentence' => 'Het huis.']])
        ->and(WordExample::query()->orderBy('id')->get()->map(fn ($e) => [$e->id, (int) $e->word_id, $e->sentence])->all())->toBe([
            [1, 1, 'Een huis.'], [2, 1, 'Het huis.'], [3, 2, 'Een boom.'], ...($adds ? [[4, 1, 'Nieuw.']] : []),
        ])
        ->and(array_column(words(), 1))->toBe(['hius', 'boom', 'lopen']);
})->with([true, false]);

it('can only add to a list in an item, which the AI then sees as context', function () {
    updateForm([['_number' => 1, 'examples' => [['sentence' => 'Nieuw.']]]], wordWithExamples(), fn (AiFormAction $action): AiFormAction => $action->targetItems('words.examples', RepeaterWrite::Append))
        ->callAction('fill')->assertNotified("1 item changed in 'Words'.")->call('save');

    expect(shownItems()[0])->toBe(['_number' => 1, 'text' => 'hius', '_read_only' => ['Examples' => [['Sentence' => 'Een hius.'], ['Sentence' => 'Het huis.']]]])
        ->and(WordExample::query()->where('word_id', 1)->pluck('sentence')->all())->toBe(['Een hius.', 'Het huis.', 'Nieuw.']);
});

it('fills the lists of a new item', function () {
    updateForm([['text' => 'fiets', 'examples' => [['sentence' => 'Een fiets.'], ['_number' => 1, 'sentence' => 'De fiets.']]]], wordWithExamples(), write: RepeaterWrite::UpdateAndAppend)
        ->callAction('fill')->call('save')->assertHasNoErrors();

    expect(WordExample::query()->where('word_id', 4)->pluck('sentence')->all())->toBe(['Een fiets.', 'De fiets.']);
});

it('refuses to replace a list in items that are updated', function () {
    $page = updateForm([], wordWithExamples(), fn (AiFormAction $action): AiFormAction => $action->targetItems('words.examples', RepeaterWrite::Replace));

    expect(fn () => $page->callAction('fill'))->toThrow(InvalidArgumentException::class, "targetItems('words.examples')");
    AiFormAction::assertNotCalled();
});

// ── Preview ──────────────────────────────────────────────────────

it('previews old and new values, and keeps what the user did meanwhile', function () {
    $page = updateForm([['_number' => 1, 'text' => 'huis', 'answer' => 'x'], ['_number' => 2, 'text' => 'bomen'], ['text' => 'fiets']], configure: fn (AiFormAction $action): AiFormAction => $action->withPreview(), write: RepeaterWrite::UpdateAndAppend)->callAction('fill');

    expect(preg_replace('/\s+/', ' ', strip_tags($page->get('solarisPreviewData.displays.words.display'))))
        ->toContain('1. hius')->toContain('Text hius huis')->toContain('Answer h x')->toContain('2. boom')->toContain('New')->toContain('fiets')->toContain('1 item stays the same.')
        ->and($page->get('data.words.record-1.text'))->toBe('hius');

    // Reordered, one deleted, one field edited.
    $items = $page->get('data.words');
    $page->set('data.words', ['record-3' => $items['record-3'], 'record-1' => [...$items['record-1'], 'text' => 'mine']])
        ->call('solarisAcceptPreview')
        ->assertNotified("2 changes in 'Words' were skipped, because you edited or deleted the same in the meantime.");

    expect(array_map(fn (array $item): array => [$item['text'], $item['answer']], array_values($page->get('data.words'))))->toBe([['lopen', null], ['mine', 'x'], ['fiets', null]]);
});

it('previews the changes in a list of an item', function () {
    $page = updateForm([['_number' => 1, 'examples' => [['_number' => 1, 'sentence' => 'Een huis.'], ['sentence' => '<b>Nieuw</b>']]]], wordWithExamples(), fn (AiFormAction $action): AiFormAction => $action->withPreview(), RepeaterWrite::UpdateAndAppend)->callAction('fill');

    expect($display = $page->get('solarisPreviewData.displays.words.display'))->toContain('&lt;b&gt;Nieuw&lt;/b&gt;')
        ->and(preg_replace('/\s+/', ' ', strip_tags($display)))->toContain('Examples')->toContain('Een hius. Een huis.');

    $page->call('solarisAcceptPreview')->call('save');

    expect(WordExample::query()->where('word_id', 1)->pluck('sentence')->all())->toBe(['Een huis.', 'Het huis.', '<b>Nieuw</b>']);
});

it('keeps the numbers of the first turn in the preview chat', function () {
    $page = updateForm([['_number' => 1, 'text' => 'huis']], configure: fn (AiFormAction $action): AiFormAction => $action->withPreview()->conversational(), refined: [['_number' => 1, 'text' => 'huizen']])->callAction('fill');

    // The user moves the first word to the end before the next turn.
    $items = $page->get('data.words');
    $page->set('data.words', [...array_slice($items, 1), 'record-1' => $items['record-1']]);

    $page->call('solarisRefinePreview', 'In the plural.')->call('solarisAcceptPreview');

    expect($page->get('data.words.record-1.text'))->toBe('huizen')->and($page->get('data.words.record-2.text'))->toBe('boom');
});

it('asks before it changes items without a preview', function () {
    $labels = null;
    updateForm([], configure: function (AiFormAction $action) use (&$labels): AiFormAction {
        return $action->before(function (AiFormAction $action) use (&$labels): void {
            $labels = $action->getFilledTargetFieldLabels();
        });
    })->callAction('fill');

    expect($labels)->toBe(['Words']);
});
