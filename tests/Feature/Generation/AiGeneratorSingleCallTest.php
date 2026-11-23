<?php

use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\Document;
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

it('uses the single-call seam instead of the agent', function () {
    SolarisAgent::fake()->preventStrayPrompts();
    $seen = null;
    $file = Document::fromString('x', 'text/plain');

    $result = singleCallGenerator()
        ->attachments([$file])
        ->singleResponseGenerator(function (string $prompt, array $attachments) use (&$seen) {
            $seen = [$prompt, $attachments];

            return ['t' => 'fake'];
        })
        ->runInline();

    expect($result->data)->toBe(['t' => 'fake'])
        ->and($seen[0])->toBe('P')
        ->and($seen[1])->toBe([$file])
        ->and($result->response)->toBeInstanceOf(StructuredAgentResponse::class)
        ->and($result->conversationId)->toBeNull()
        ->and($result->usage->promptTokens ?? 0)->toBe(0);

    SolarisAgent::assertNeverPrompted();
});

it('propagates an exception thrown by the seam unchanged', function () {
    singleCallGenerator()
        ->singleResponseGenerator(fn () => throw new AiException('boom'))
        ->runInline();
})->throws(AiException::class, 'boom');

it('fires no Solaris response event itself on the seam path', function () {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);

    singleCallGenerator()->singleResponseGenerator(fn () => ['t' => 'x'])->runInline();

    Event::assertNotDispatched(SolarisResponseReceived::class);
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

it('logs prompt and response on the seam path', function () {
    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);

    $messages = [];
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->withArgs(function (string $m, array $c) use (&$messages) {
        $messages[$m] = $c;

        return true;
    });

    singleCallGenerator()->singleResponseGenerator(fn () => ['t' => 'x'])->runInline();

    expect(array_keys($messages))->toBe(['Filament Solaris — Prompt', 'Filament Solaris — Response'])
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
