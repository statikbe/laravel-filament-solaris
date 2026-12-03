<?php

use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Factories\TextFactory;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Support\FactorySchema;
use Statikbe\FilamentSolaris\Support\SolarisPromptLogger;

function singleCallGenerator(): AiGenerator
{
    return AiGenerator::make()->prompt('P')->schema(fn ($s) => ['t' => $s->string()]);
}

it('answers a single call through AiGenerator::fake()', function () {
    $fake = AiGenerator::fake(['t' => 'fake']);
    $file = Document::fromString('x', 'text/plain');

    $result = singleCallGenerator()
        ->attachments([$file])
        ->runInline();

    expect($result->data)->toBe(['t' => 'fake'])
        ->and($result->response)->toBeInstanceOf(StructuredAgentResponse::class)
        ->and($result->conversationId)->toBeNull()
        ->and($result->usage->inputTokens ?? 0)->toBe(0);

    $fake->assertCalledTimes(1);
    $fake->assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'P'
        && $prompt->attachments->all() === [$file]);
});

it('propagates an AiException thrown by the fake unchanged', function () {
    AiGenerator::fakeEach([new AiException('boom')]);

    singleCallGenerator()->runInline();
})->throws(AiException::class, 'boom');

it('fires the Solaris response event under the fake, like a real call', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    AiGenerator::fake(['t' => 'x']);

    singleCallGenerator()->runInline();

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertNotDispatched(SolarisResponseFailed::class);
});

it('logs prompt, agent schema and response on a real single call', function () {
    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);
    SolarisAgent::fake([['t' => 'hi']]);

    $messages = [];
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->withArgs(function (string $m, array $c) use (&$messages) {
        $messages[$m] = $c;

        return true;
    });

    singleCallGenerator()->runInline();

    expect($messages)->toHaveKeys([
        'Filament Solaris — Prompt',
        'Filament Solaris — Agent Schema',
        'Filament Solaris — Response',
    ])
        ->and($messages['Filament Solaris — Prompt']['prompt'])->toBe('P')
        ->and($messages['Filament Solaris — Prompt']['schema'])->toHaveKey('t')
        ->and($messages['Filament Solaris — Response']['response'])->toBe(['t' => 'hi']);
});

it('logs prompt, agent schema and response under the fake', function () {
    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);

    $messages = [];
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->withArgs(function (string $m, array $c) use (&$messages) {
        $messages[$m] = $c;

        return true;
    });

    AiGenerator::fake(['t' => 'x']);

    singleCallGenerator()->runInline();

    expect(array_keys($messages))->toBe(['Filament Solaris — Prompt', 'Filament Solaris — Agent Schema', 'Filament Solaris — Usage', 'Filament Solaris — Response'])
        ->and($messages['Filament Solaris — Response']['response'])->toBe(['t' => 'x']);
});

it('keeps log() output identical through logPrompt()', function () {
    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);

    $factory = new TextFactory(
        TextInput::make('title')
    );

    $contexts = [];
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->twice()->withArgs(function (string $m, array $c) use (&$contexts) {
        $contexts[] = $c;

        return true;
    });

    SolarisPromptLogger::log('p', ['title' => $factory]);
    SolarisPromptLogger::logPrompt('p', FactorySchema::resolver(['title' => $factory]));

    expect($contexts[0])->toBe($contexts[1])->and($contexts[0]['schema'])->toHaveKey('title');
});
