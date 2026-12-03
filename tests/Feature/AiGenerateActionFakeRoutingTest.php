<?php

use Illuminate\Container\Container;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Support\HandlerInvocations;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\FakeRouter;
use Statikbe\FilamentSolaris\Tests\Fixtures\AiFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ProbeGenerateAction;

// Spec 58: AiGenerateAction runs only its real path; the fake answers through
// laravel/ai and sees handler calls through HandlerInvocations.

function summariseAction(string $class = AiGenerateAction::class, ?array &$received = null): AiGenerateAction
{
    return $class::make('summarise')
        ->prompt('Summarise the catalogue.')
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])
        ->handleUsing(function (array $data) use (&$received): void {
            $received = $data;
        });
}

it('gives an AiFormAction and an AiGenerateAction faked in one test each their own response and counts', function () {
    AiFormAction::fake(['summary' => 'Form summary.']);
    AiGenerateAction::fake(['summary' => 'Generated summary.']);

    Livewire::test(AiFormComponent::class)
        ->fillForm(['title' => 'Title', 'body' => 'Body'])
        ->callAction('generateSummary')
        ->assertHasNoActionErrors()
        ->assertFormSet(['summary' => 'Form summary.']);

    $received = null;
    summariseAction(received: $received)->execute();

    expect($received)->toBe(['summary' => 'Generated summary.']);

    AiFormAction::assertCalledTimes(1);
    AiGenerateAction::assertCalledTimes(1);
    AiGenerateAction::assertHandledWith(fn (array $data) => expect($data)->toBe(['summary' => 'Generated summary.']));

    AiFormActionFake::getInstance()->assertPrompted(fn (AgentPrompt $p) => $p->contains('Summarize the content in one sentence.'));
    AiGenerateActionFake::getInstance()->assertPrompted(fn (AgentPrompt $p) => $p->contains('Summarise the catalogue.'));
    expect(AiFormActionFake::getInstance()->prompts())->toHaveCount(1)
        ->and(AiGenerateActionFake::getInstance()->prompts())->toHaveCount(1);
});

it('records the handler call of a subclass action on the AiGenerateAction fake', function () {
    AiGenerateAction::fake(['summary' => 'From the subclass.']);

    summariseAction(ProbeGenerateAction::class)->execute();

    AiGenerateAction::assertHandledWith(fn (array $data) => expect($data)->toBe(['summary' => 'From the subclass.']));
});

it('records handler calls under Event::fake()', function () {
    Event::fake();
    AiGenerateAction::fake(['summary' => 'Still seen.']);

    summariseAction()->execute();

    AiGenerateAction::assertHandledWith(fn (array $data) => expect($data)->toBe(['summary' => 'Still seen.']));
});

it('does not record handler calls of an action whose class has no fake', function () {
    AiFormAction::fake(['summary' => 'unused']);
    $observed = AiFormActionFake::getInstance();

    // The AiGenerateAction call has no fake of its own: it fails, the handler never runs.
    $received = null;
    summariseAction(received: $received)->execute();

    expect($received)->toBeNull();
    $observed->assertNotCalled();
    expect(AiGenerateActionFake::isActive())->toBeFalse();

    // The un-faked call fails the test when the fakes are reset.
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.AiGenerateAction::class);
});

it('observes handler calls only while a Solaris fake is active', function () {
    expect(Container::getInstance()->bound(HandlerInvocations::class))->toBeFalse();

    // Without a Solaris fake the action still runs its handler; nothing observes it.
    SolarisAgent::fake([['summary' => 'Real path.']]);
    $received = null;
    summariseAction(received: $received)->execute();

    expect($received)->toBe(['summary' => 'Real path.'])
        ->and(Container::getInstance()->bound(HandlerInvocations::class))->toBeFalse();
});

it('stops observing handler calls once the last fake is reset', function () {
    AiGenerateAction::fake(['summary' => 'x']);

    expect(Container::getInstance()->bound(HandlerInvocations::class))->toBeTrue();

    AiGenerateActionFake::reset();

    expect(Container::getInstance()->bound(HandlerInvocations::class))->toBeFalse();

    HandlerInvocations::notify(AiGenerateAction::class, ['ignored' => true]); // no observer: a no-op
});
