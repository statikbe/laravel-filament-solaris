<?php

use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Enums\Evidence;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AnnotationFormComponent;

beforeEach(function () {
    AiFormActionFake::reset();
});

afterEach(function () {
    AiFormActionFake::reset();
});

function annotated(): Testable
{
    AiFormAction::fake([
        'summary' => ['value' => 'S', 'evidence' => 'verbatim'],
        'category' => ['value' => 'tech', 'evidence' => 'derived'],
        'is_featured' => ['value' => true, 'evidence' => 'derived'],
        'tagline' => ['value' => 'Tag', 'evidence' => 'verbatim'],
    ]);

    return Livewire::test(AnnotationFormComponent::class)
        ->fillForm(['title' => 'Hello', 'body' => 'B'])
        ->callAction('annotateRender');
}

/**
 * The field as the last request rendered it (the hint closures were applied
 * to this instance by the render hook).
 */
function renderedField(Testable $livewire, string $name): Field
{
    return $livewire->instance()->getSchema('form')->getFlatFields(withHidden: true)[$name];
}

it('shows the annotation beside the field after a direct write', function () {
    annotated()->assertSee(Evidence::Verbatim->getLabel());
});

it('appends to the consumer hint', function () {
    annotated()->assertSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false);
});

it('keeps the consumer colour, icon and tooltip', function () {
    $lw = annotated()
        ->assertSee('Theirs')
        ->assertSee('fi-color-danger')
        ->assertSee(Evidence::Derived->getLabel());

    $field = renderedField($lw, 'is_featured');

    expect($field->getHint())->toBe(Evidence::Derived->getLabel())
        ->and($field->getHintColor())->toBe('danger')
        ->and($field->getHintIcon())->toBe('heroicon-o-star')
        ->and($field->getHintIconTooltip())->toBe('Theirs');
});

it('uses the annotation colour when the consumer set none', function () {
    $field = renderedField(annotated(), 'category');

    expect($field->getHint())->toBe(Evidence::Derived->getLabel())
        ->and($field->getHintColor())->toBe(Evidence::Derived->getColor())
        ->and($field->getHintIcon())->toBeNull()
        ->and($field->getHintIconTooltip())->toBeNull();
});

it('survives an unrelated later request', function () {
    annotated()
        ->set('data.title', 'other')
        ->assertSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false);
});

it('disappears once the field is edited and returns on undo', function () {
    $lw = annotated()
        ->set('data.summary', 'mine')
        ->assertDontSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false)
        ->assertSee('Consumer hint');

    expect(renderedField($lw, 'summary')->getHint())->toBe('Consumer hint');

    $lw->set('data.summary', 'S')
        ->assertSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false);
});

it('keeps Select and Toggle annotations after a round-trip', function () {
    $lw = annotated()->set('data.title', 'other');

    expect(renderedField($lw, 'category')->getHint())->toBe(Evidence::Derived->getLabel())
        ->and(renderedField($lw, 'is_featured')->getHint())->toBe(Evidence::Derived->getLabel());
});

it('leaves fields without an entry untouched', function () {
    $lw = annotated();
    $title = renderedField($lw, 'title');

    expect($title->getHint())->toBeNull()
        ->and($title->getHintColor())->toBeNull()
        ->and($title->getHintIcon())->toBeNull()
        ->and($title->getHintIconTooltip())->toBeNull();

    $plain = Livewire::test(AnnotationFormComponent::class)->html();
    $after = $lw->html();

    // The title's wrapper renders the same markup with or without annotations elsewhere.
    $titleBlock = fn (string $html): string => (string) str($html)
        ->after('data.title')->before('data.body')
        ->replaceMatches('/wire:key="[^".]+\./', 'wire:key="');

    expect($titleBlock($after))->toBe($titleBlock($plain));
});

it('does not double-append on repeated renders', function () {
    $lw = annotated()
        ->set('data.title', 'one')
        ->set('data.title', 'two');

    expect(substr_count($lw->html(), 'Consumer hint · '))->toBe(1);
});

it('keeps a closure consumer hint evaluating', function () {
    $lw = annotated()
        ->assertSee('Len 5 · '.Evidence::Verbatim->getLabel(), escape: false)
        ->set('data.title', 'Hi')
        ->assertSee('Len 2 · '.Evidence::Verbatim->getLabel(), escape: false);

    $lw->set('data.tagline', 'edited')
        ->assertSee('Len 2')
        ->assertDontSee('Len 2 · ', escape: false);
});

it('keeps an Htmlable consumer hint raw and escapes the appended text', function () {
    AiFormAction::fake(['headline' => ['value' => 'H', 'evidence' => 'verbatim']]);

    Livewire::test(AnnotationFormComponent::class)
        ->fillForm(['title' => 'T'])
        ->callAction('annotateHtmlable')
        ->assertSee('<b>x</b> · &lt;i&gt;ours&lt;/i&gt;', escape: false)
        ->assertDontSee('<i>ours</i>', escape: false);
});

it('ignores an entry whose field is no longer in the schema', function () {
    annotated()
        ->call('injectAnnotation', 'data.gone', 'form', 'x')
        ->set('data.title', 'other')
        ->assertDontSee('Ghost')
        ->assertSee(Evidence::Verbatim->getLabel());
});

it('skips an entry without a schema', function () {
    annotated()
        ->call('injectAnnotation', 'data.title', null, 'Hello')
        ->set('data.body', 'other')
        ->assertDontSee('Ghost')
        ->assertSee(Evidence::Verbatim->getLabel());
});

it('changes nothing when no annotations are stored', function () {
    $lw = Livewire::test(AnnotationFormComponent::class);

    expect(renderedField($lw, 'summary')->getMeta('solaris.annotated'))->toBeNull();
});

it('annotates only the repeater item that was written', function () {
    AiFormAction::fake(['name' => ['value' => 'Better', 'evidence' => 'derived']]);

    $lw = Livewire::test(AnnotationFormComponent::class);
    [$first, $second] = array_keys($lw->get('data.items'));

    $lw->callAction(TestAction::make('annotateItem')->schemaComponent("items.$first.name"))
        ->assertSee(Evidence::Derived->getLabel());

    $items = renderedField($lw, 'items')->getItems();

    expect($items[$first]->getFlatFields()['name']->getHint())->toBe(Evidence::Derived->getLabel())
        ->and($items[$second]->getFlatFields()['name']->getHint())->toBeNull();

    $lw->set("data.items.$first.name", 'Mine')
        ->assertDontSee(Evidence::Derived->getLabel());
});

it('still finds the HasHint properties it reads raw', function () {
    // FieldAnnotationDecorator::rawHintConfig() reads these protected
    // properties directly; this fails loudly if Filament renames them.
    foreach (['hint', 'hintColor', 'hintIcon', 'hintIconTooltip'] as $property) {
        expect(property_exists(TextInput::class, $property))->toBeTrue("HasHint::\${$property} is gone");
    }
});

it('renders the annotation icon when the consumer set none', function () {
    AiFormAction::fake([
        'summary' => ['value' => 'S', 'evidence' => 'verbatim'],
        'category' => ['value' => 'tech', 'evidence' => 'derived'],
    ]);

    $lw = Livewire::test(AnnotationFormComponent::class)
        ->fillForm(['title' => 'T'])
        ->callAction('annotateOverride');

    $field = renderedField($lw, 'category');

    expect($field->getHint())->toBe('From source')
        ->and($field->getHintIcon())->toBe(Heroicon::ShieldCheck);

    // The category's label row: hint text followed by the hint icon.
    $hintRow = (string) str($lw->html())->after('for="form.category"')->before('fi-fo-field-content-col');

    // One element carrying both classes, in any order (Filament 5.12 reordered them).
    expect($hintRow)->toContain('From source')
        ->toMatch('/class="(?=[^"]*\bfi-sc-icon\b)(?=[^"]*\bfi-color-success\b)[^"]*"/');
});

it('keeps the annotation of a field that is hidden and shown again', function () {
    AiFormAction::fake(['note' => ['value' => 'N', 'evidence' => 'verbatim']]);

    $lw = Livewire::test(AnnotationFormComponent::class)
        ->fillForm(['title' => 'T'])
        ->callAction('annotateNote')
        ->assertSee(Evidence::Verbatim->getLabel())
        ->set('data.show_note', false)
        ->assertHasNoErrors()
        ->assertDontSee(Evidence::Verbatim->getLabel());

    $lw->set('data.show_note', true)
        ->assertSee(Evidence::Verbatim->getLabel());

    expect(renderedField($lw, 'note')->getHint())->toBe(Evidence::Verbatim->getLabel());
});
