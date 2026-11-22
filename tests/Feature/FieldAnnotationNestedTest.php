<?php

use Filament\Actions\Testing\TestAction;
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

it('annotates only the accepted fields after preview Accept', function () {
    AiFormAction::fake([
        'summary' => ['value' => 'S', 'evidence' => 'verbatim'],
        'category' => ['value' => 'tech', 'evidence' => 'derived'],
    ]);

    Livewire::test(AnnotationFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('annotatePreview')
        ->set('solarisPreviewSelected', ['summary'])
        ->call('solarisAcceptPreview')
        ->assertFormSet(['summary' => 'S', 'category' => null])
        ->assertSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false)
        ->assertDontSee(Evidence::Derived->getLabel());
});

it('annotates one repeater item, not its siblings', function () {
    AiFormAction::fake(['name' => ['value' => 'AI name', 'evidence' => 'verbatim']]);

    $lw = Livewire::test(AnnotationFormComponent::class);
    [$first, $second] = array_keys($lw->get('data.items'));

    $lw->callAction(TestAction::make('annotateItem')->schemaComponent("items.$first.name"));

    expect($lw->get('solarisFieldAnnotations'))->toHaveKey("data.items.$first.name")
        ->not->toHaveKey("data.items.$second.name");

    $lw->assertSee(Evidence::Verbatim->getLabel())
        ->set("data.items.$first.name", 'mine')
        ->assertDontSee(Evidence::Verbatim->getLabel());
});

it('annotates a field inside a builder block', function () {
    AiFormAction::fake(['heading' => ['value' => 'AI heading', 'evidence' => 'derived']]);

    $lw = Livewire::test(AnnotationFormComponent::class);
    [$first, $second] = array_keys($lw->get('data.blocks'));

    $lw->callAction(TestAction::make('annotateBlock')->schemaComponent("blocks.$first.data.heading"))
        ->assertSet("data.blocks.$first.data.heading", 'AI heading')
        ->assertSet("data.blocks.$second.data.heading", 'Outro');

    expect($lw->get('solarisFieldAnnotations'))->toHaveKey("data.blocks.$first.data.heading")
        ->not->toHaveKey("data.blocks.$second.data.heading");

    $lw->assertSee(Evidence::Derived->getLabel())
        ->set("data.blocks.$first.data.heading", 'mine')
        ->assertDontSee(Evidence::Derived->getLabel());
});

it('annotates a field inside a nested repeater', function () {
    AiFormAction::fake(['label' => ['value' => 'AI tag', 'evidence' => 'verbatim']]);

    $lw = Livewire::test(AnnotationFormComponent::class);
    $item = array_key_first($lw->get('data.items'));
    [$first, $second] = array_keys($lw->get("data.items.$item.tags"));

    $lw->callAction(TestAction::make('annotateTag')->schemaComponent("items.$item.tags.$first.label"))
        ->assertSet("data.items.$item.tags.$first.label", 'AI tag');

    expect($lw->get('solarisFieldAnnotations'))->toHaveKey("data.items.$item.tags.$first.label")
        ->not->toHaveKey("data.items.$item.tags.$second.label");

    $lw->assertSee(Evidence::Verbatim->getLabel())
        ->set("data.items.$item.tags.$first.label", 'mine')
        ->assertDontSee(Evidence::Verbatim->getLabel());
});

it('shows the annotation again after re-running on an edited field', function () {
    AiFormAction::fake([
        'summary' => ['value' => 'S', 'evidence' => 'verbatim'],
        'category' => ['value' => 'tech', 'evidence' => 'derived'],
    ]);

    $lw = Livewire::test(AnnotationFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('annotateDirect')
        ->assertSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false)
        ->set('data.summary', 'mine')
        ->assertDontSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false);

    $lw->callAction('annotateDirect')
        ->assertFormSet(['summary' => 'S'])
        ->assertSee('Consumer hint · '.Evidence::Verbatim->getLabel(), escape: false);
});
