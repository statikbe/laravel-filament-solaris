<?php

use Filament\Actions\Testing\TestAction;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Enums\Evidence;
use Statikbe\FilamentSolaris\Support\Metadata\FieldAnnotation;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AnnotationFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\MissingPreviewTraitComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\PreviewFormComponent;

beforeEach(function () {
    AiFormActionFake::reset();
    AnnotationFormComponent::$annotationCalls = [];
    PreviewFormComponent::$written = [];
});

afterEach(function () {
    AiFormActionFake::reset();
});

/**
 * @return array<string, array<string, mixed>>
 */
function annotationEnvelopes(string $evidence = 'verbatim'): array
{
    return [
        'summary' => ['value' => 'S', 'evidence' => $evidence],
        'category' => ['value' => 'tech', 'evidence' => 'derived'],
    ];
}

function annotationForm(): Testable
{
    return Livewire::test(AnnotationFormComponent::class)->fillForm(['title' => 'T', 'body' => 'B']);
}

function storedAnnotationText(Testable $livewire, string $path): string
{
    return FieldAnnotation::fromArray($livewire->get('solarisFieldAnnotations')[$path]['annotation'])->text;
}

it('stores one entry per written field with the written value', function () {
    AiFormAction::fake(annotationEnvelopes());

    $lw = annotationForm()->callAction('annotateDirect');

    $stored = $lw->get('solarisFieldAnnotations');

    expect($stored)->toHaveKeys(['data.summary', 'data.category'])
        ->toHaveCount(2)
        ->and($stored['data.summary']['value'])->toBe('S')
        ->and($stored['data.summary']['schema'])->toBe('form')
        ->and($stored['data.category']['value'])->toBe('tech')
        ->and(storedAnnotationText($lw, 'data.summary'))->toBe(Evidence::Verbatim->getLabel())
        ->and(storedAnnotationText($lw, 'data.category'))->toBe(Evidence::Derived->getLabel())
        ->and(FieldAnnotation::fromArray($stored['data.summary']['annotation'])->color)->toBe('success');
});

it('stores nothing without annotateFields()', function () {
    AiFormAction::fake([
        'summary' => ['value' => 'S', 'evidence' => 'verbatim'],
        'category' => ['value' => 'tech', 'evidence' => 'derived'],
    ]);

    Livewire::test(PreviewFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateWithMetadata')
        ->assertFormSet(['summary' => 'S'])
        ->assertSet('solarisFieldAnnotations', []);
});

it('stores no entry for a failed field', function () {
    AiFormAction::fake(['summary' => ['value' => 'S', 'evidence' => 'verbatim']]);

    $stored = annotationForm()->callAction('annotateDirect')->get('solarisFieldAnnotations');

    expect(array_keys($stored))->toBe(['data.summary']);
});

it('replaces stale entries on a re-run', function () {
    AiFormAction::fake(annotationEnvelopes('verbatim'));
    $lw = annotationForm()->callAction('annotateDirect');

    expect(storedAnnotationText($lw, 'data.summary'))->toBe(Evidence::Verbatim->getLabel());

    AiFormActionFake::reset();
    AiFormAction::fake(annotationEnvelopes('derived'));
    $lw->callAction('annotateDirect');

    expect(storedAnnotationText($lw, 'data.summary'))->toBe(Evidence::Derived->getLabel())
        ->and($lw->get('solarisFieldAnnotations'))->toHaveCount(2);
});

it('clears a field entry when the re-run yields no annotation', function () {
    AiFormAction::fake(annotationEnvelopes());
    $lw = annotationForm()->callAction('annotateDirect');

    expect($lw->get('solarisFieldAnnotations'))->toHaveCount(2);

    $lw->callAction('annotateNull');

    expect($lw->get('solarisFieldAnnotations'))->toBe([]);
});

it('stores only accepted fields from the preview', function () {
    AiFormAction::fake(annotationEnvelopes());

    $lw = annotationForm()
        ->callAction('annotatePreview')
        ->set('solarisPreviewSelected', ['summary'])
        ->call('solarisAcceptPreview');

    $stored = $lw->get('solarisFieldAnnotations');

    expect(array_keys($stored))->toBe(['data.summary'])
        ->and($stored['data.summary']['value'])->toBe('S')
        ->and($stored['data.summary']['schema'])->toBe('form');
});

it('stores nothing while the preview is open', function () {
    AiFormAction::fake(annotationEnvelopes());

    annotationForm()
        ->callAction('annotatePreview')
        ->assertSet('solarisFieldAnnotations', []);
});

it('passes $metadata, $fieldName and $value to the override', function () {
    AiFormAction::fake(annotationEnvelopes());

    $lw = annotationForm()->callAction('annotateOverride');

    expect(AnnotationFormComponent::$annotationCalls)->toBe([
        ['metadata' => ['evidence' => 'verbatim'], 'fieldName' => 'summary', 'value' => 'S'],
        ['metadata' => ['evidence' => 'derived'], 'fieldName' => 'category', 'value' => 'tech'],
    ]);

    $annotation = FieldAnnotation::fromArray($lw->get('solarisFieldAnnotations')['data.summary']['annotation']);

    expect($annotation->text)->toBe('From source')
        ->and($annotation->icon)->toBe(Heroicon::ShieldCheck);
});

it('throws when the override returns a non-FieldAnnotation', function () {
    AiFormAction::fake(annotationEnvelopes());

    annotationForm()->callAction('annotateInvalid');
})->throws(InvalidArgumentException::class, 'annotateFields() must return a');

it('throws when annotateFields() is on without fieldMetadata()', function () {
    AiFormAction::fake(['summary' => 'S', 'category' => 'tech']);

    try {
        annotationForm()->callAction('annotateNoMetadata');
        $this->fail('Expected an InvalidArgumentException.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('annotateFields()')->toContain('fieldMetadata()');
    }

    AiFormAction::assertNotCalled();
});

it('requires the host trait when annotating without a preview', function () {
    AiFormAction::fake(['summary' => ['value' => 'S', 'evidence' => 'verbatim']]);

    Livewire::test(MissingPreviewTraitComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('annotateSummary');
})->throws(RuntimeException::class, 'annotateFields()');

it('rejects a client write to solarisFieldAnnotations', function () {
    AiFormAction::fake(annotationEnvelopes());

    $lw = annotationForm()->callAction('annotateDirect');

    expect(fn () => $lw->set('solarisFieldAnnotations', []))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('stores nothing from a closure-keys metadata without an override', function () {
    AiFormAction::fake(annotationEnvelopes());

    annotationForm()
        ->callAction('annotateClosureKeys')
        ->assertFormSet(['summary' => 'S'])
        ->assertSet('solarisFieldAnnotations', []);
});

it('resolves the repeater item action and stores the absolute item path', function () {
    AiFormAction::fake(['name' => ['value' => 'Better', 'evidence' => 'derived']]);

    $lw = Livewire::test(AnnotationFormComponent::class);
    $key = array_key_first($lw->get('data.items'));

    $lw->callAction(TestAction::make('annotateItem')->schemaComponent("items.$key.name"));

    $stored = $lw->get('solarisFieldAnnotations');

    expect(array_keys($stored))->toBe(["data.items.$key.name"])
        ->and($stored["data.items.$key.name"]['value'])->toBe('Better')
        ->and($stored["data.items.$key.name"]['schema'])->toBe('form');
});
