<?php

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

/**
 * Filament state casts turn the written value into another type on `$set`
 * (int option key -> "2", "5" -> 5.0, ...). The annotation must still match.
 */
function castAnnotated(): Testable
{
    AiFormAction::fake([
        'priority' => ['value' => 2, 'evidence' => 'verbatim'],
        'word_count' => ['value' => '5', 'evidence' => 'verbatim'],
        'topics' => ['value' => [1, 2], 'evidence' => 'verbatim'],
        'content' => ['value' => '<p>Hello world</p>', 'evidence' => 'verbatim'],
    ]);

    return Livewire::test(AnnotationFormComponent::class)
        ->fillForm(['title' => 'Hello', 'body' => 'B'])
        ->callAction('annotateCast');
}

function castHint(Testable $livewire, string $name): mixed
{
    return $livewire->instance()->getSchema('form')->getFlatFields(withHidden: true)[$name]->getHint();
}

dataset('cast fields', ['priority', 'word_count', 'topics', 'content']);

it('shows the annotation on a cast field after the write', function (string $field) {
    expect(castHint(castAnnotated(), $field))->toBe(Evidence::Verbatim->getLabel());
})->with('cast fields');

it('keeps the annotation on a cast field after an unrelated round-trip', function (string $field) {
    $lw = castAnnotated()->set('data.title', 'other');

    expect(castHint($lw, $field))->toBe(Evidence::Verbatim->getLabel());
})->with('cast fields');

it('hides the annotation once a cast field is edited', function (string $field, mixed $edited) {
    $lw = castAnnotated()->set("data.$field", $edited);

    expect(castHint($lw, $field))->toBeNull();
})->with([
    ['priority', '1'],
    ['word_count', 7],
    ['topics', ['1']],
    ['content', '<p>Mine</p>'],
]);
