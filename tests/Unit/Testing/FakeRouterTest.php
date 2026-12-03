<?php

use Filament\Actions\Action;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Ai;
use Laravel\Ai\Image;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Transcription;
use PHPUnit\Framework\AssertionFailedError;
use Statikbe\FilamentSolaris\Actions\SolarisAction;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Statikbe\FilamentSolaris\Testing\FakeRouter;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\FirstCaller;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\FirstCallerChild;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\FirstCallerFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\ScriptedFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\SecondCaller;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\SecondCallerFake;

function promptSolarisAgent(string $prompt, string $agentClass = SolarisAgent::class): array
{
    /** @var SolarisAgent $agent */
    $agent = new $agentClass;

    return $agent
        ->configure('You summarise.', [], fn (JsonSchema $schema): array => ['summary' => $schema->string()])
        ->prompt($prompt)
        ->toArray();
}

function promptAs(string $caller, string $prompt, string $agentClass = SolarisAgent::class): array
{
    return AiCallContext::run($caller, fn (): array => promptSolarisAgent($prompt, $agentClass));
}

afterEach(function () {
    FakeRouter::reset();
});

// --- AiCallContext ---

it('has no caller outside a call', function () {
    expect(AiCallContext::current())->toBeNull();
});

it('exposes the caller inside a call and returns the call result', function () {
    $result = AiCallContext::run(FirstCaller::class, fn () => AiCallContext::current());

    expect($result)->toBe(FirstCaller::class)
        ->and(AiCallContext::current())->toBeNull();
});

it('restores the outer caller after a nested call', function () {
    $seen = AiCallContext::run(FirstCaller::class, function (): array {
        $inner = AiCallContext::run(SecondCaller::class, fn () => AiCallContext::current());

        return [$inner, AiCallContext::current()];
    });

    expect($seen)->toBe([SecondCaller::class, FirstCaller::class]);
});

it('restores the outer caller when a nested call throws', function () {
    $outer = AiCallContext::run(FirstCaller::class, function () {
        try {
            AiCallContext::run(SecondCaller::class, fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }

        return AiCallContext::current();
    });

    expect($outer)->toBe(FirstCaller::class)
        ->and(AiCallContext::current())->toBeNull();
});

// --- Routing ---

it('routes each call to the fake of the class that started it', function () {
    FirstCallerFake::activate()->replyWith = ['summary' => 'first'];
    SecondCallerFake::activate()->replyWith = ['summary' => 'second'];

    expect(promptAs(FirstCaller::class, 'a'))->toBe(['summary' => 'first'])
        ->and(promptAs(SecondCaller::class, 'b'))->toBe(['summary' => 'second']);

    FirstCallerFake::getInstance()->assertCalledTimes(1);
    SecondCallerFake::getInstance()->assertCalledTimes(1);
});

it('routes the conversational agent through the same fakes', function () {
    FirstCallerFake::activate()->replyWith = ['summary' => 'conversational'];

    expect(promptAs(FirstCaller::class, 'a', ConversationalSolarisAgent::class))
        ->toBe(['summary' => 'conversational']);
});

it('routes a subclass of a faked caller to the parent fake', function () {
    FirstCallerFake::activate()->replyWith = ['summary' => 'parent'];

    expect(promptAs(FirstCallerChild::class, 'a'))->toBe(['summary' => 'parent']);
});

it('throws for a caller without a fake while another fake is active, and fails the test on reset', function () {
    FirstCallerFake::activate();

    expect(fn () => promptAs(SecondCaller::class, 'a'))->toThrow(RuntimeException::class, 'No Solaris fake for '.SecondCaller::class);
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.SecondCaller::class);
});

it('throws for a call without a caller while a fake is active, and fails the test on reset', function () {
    FirstCallerFake::activate();

    expect(fn () => promptSolarisAgent('a'))->toThrow(RuntimeException::class, 'No Solaris fake for an unknown caller');
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for an unknown caller');
});

it('reports an un-faked call when the last fake is forgotten, not before', function () {
    FirstCallerFake::activate();
    SecondCallerFake::activate();

    expect(fn () => promptSolarisAgent('a'))->toThrow(RuntimeException::class);

    FirstCallerFake::reset();
    expect(fn () => SecondCallerFake::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for an unknown caller');

    // Reported once: the router starts clean again.
    FakeRouter::reset();
});

it('throws a Throwable reply from the fake', function () {
    FirstCallerFake::activate()->replyWith = new LogicException('provider down');

    promptAs(FirstCaller::class, 'a');
})->throws(LogicException::class, 'provider down');

it('fakes both agents, images and transcriptions once a fake is registered', function () {
    expect(SolarisAgent::isFaked())->toBeFalse()
        ->and(ConversationalSolarisAgent::isFaked())->toBeFalse();

    FirstCallerFake::activate();

    expect(SolarisAgent::isFaked())->toBeTrue()
        ->and(ConversationalSolarisAgent::isFaked())->toBeTrue()
        ->and(Image::isFaked())->toBeTrue()
        ->and(Ai::transcriptionsAreFaked())->toBeTrue()
        ->and(FakeRouter::isActive())->toBeTrue();
});

// --- Reset ---

it('reset removes every fake it installed', function () {
    FirstCallerFake::activate();
    SecondCallerFake::activate();

    FakeRouter::reset();

    expect(SolarisAgent::isFaked())->toBeFalse()
        ->and(ConversationalSolarisAgent::isFaked())->toBeFalse()
        ->and(Image::isFaked())->toBeFalse()
        ->and(Ai::transcriptionsAreFaked())->toBeFalse()
        ->and(FakeRouter::isActive())->toBeFalse()
        ->and(FirstCallerFake::isActive())->toBeFalse()
        ->and(SecondCallerFake::isActive())->toBeFalse();
});

// --- Mixing with the app's own laravel/ai fakes ---

it('refuses a Solaris fake when the app already faked an agent, images or transcriptions', function (Closure $appFake, string $message) {
    $appFake();

    expect(fn () => FirstCallerFake::activate())->toThrow(LogicException::class, $message);

    // Nothing half-installed: neither agent class is faked by the router.
    expect(FakeRouter::isActive())->toBeFalse()
        ->and(FirstCallerFake::isActive())->toBeFalse()
        ->and(SolarisAgent::isFaked() && ConversationalSolarisAgent::isFaked())->toBeFalse();
})->with([
    'SolarisAgent' => [fn () => SolarisAgent::fake(), 'SolarisAgent is already faked directly (SolarisAgent::fake()); don\'t mix that with Solaris fakes. Use FirstCaller::fake() and assertPrompted() instead.'],
    'ConversationalSolarisAgent' => [fn () => ConversationalSolarisAgent::fake(), 'ConversationalSolarisAgent is already faked directly'],
    'images' => [fn () => Image::fake(), 'Image generation is already faked directly (Image::fake())'],
    'transcriptions' => [fn () => Transcription::fake(), 'Transcription is already faked directly (Transcription::fake())'],
]);

it('leaves the app fake in place when it refuses', function () {
    $appGateway = Image::fake();

    try {
        FirstCallerFake::activate();
    } catch (LogicException) {
    }

    FakeRouter::reset();

    expect(Ai::fakeImageGateway())->toBe($appGateway);
});

it('hints in failed assertions when the app faked an agent directly after a Solaris fake', function () {
    $fake = FirstCallerFake::activate();
    SolarisAgent::fake([['summary' => 'direct']]);

    expect(promptAs(FirstCaller::class, 'a'))->toBe(['summary' => 'direct'])
        ->and(fn () => $fake->assertCalled())
        ->toThrow(AssertionFailedError::class, 'SolarisAgent faked directly after a Solaris fake was activated')
        ->and(fn () => $fake->assertCalledTimes(1))
        ->toThrow(AssertionFailedError::class, 'SolarisAgent faked directly after a Solaris fake was activated')
        ->and(fn () => $fake->assertPrompted(fn (): bool => true))
        ->toThrow(AssertionFailedError::class, 'SolarisAgent faked directly after a Solaris fake was activated');
});

it('gives no hint when nothing replaced the router fakes', function () {
    $fake = FirstCallerFake::activate();

    expect(FakeRouter::replacedFakesHint())->toBeNull();

    try {
        $fake->assertCalled();
    } catch (AssertionFailedError $e) {
        expect($e->getMessage())->not->toContain('faked directly');
    }
});

// --- Callers ---

it('refuses a caller that is too generic or not a concrete class', function (string $caller) {
    FakeRouter::register($caller, new FirstCallerFake);
})->with([
    'Filament action base' => Action::class,
    'Solaris action base' => SolarisAction::class,
    'abstract class' => ScriptedFake::class,
    'unknown class' => 'App\\Missing\\Action',
])->throws(LogicException::class);

it('keeps the laravel/ai fakes while another Solaris fake is still active', function () {
    FirstCallerFake::activate();
    SecondCallerFake::activate();

    FirstCallerFake::reset();

    expect(FirstCallerFake::isActive())->toBeFalse()
        ->and(SecondCallerFake::isActive())->toBeTrue()
        ->and(SolarisAgent::isFaked())->toBeTrue();

    SecondCallerFake::reset();

    expect(SolarisAgent::isFaked())->toBeFalse()
        ->and(FakeRouter::isActive())->toBeFalse();
});

it('starts every application without fakes', function () {
    FirstCallerFake::activate();

    $this->refreshApplication();

    expect(FirstCallerFake::isActive())->toBeFalse()
        ->and(FakeRouter::isActive())->toBeFalse()
        ->and(SolarisAgent::isFaked())->toBeFalse();
});

// --- SolarisFake base ---

it('activates, exposes and resets a fake', function () {
    expect(FirstCallerFake::isActive())->toBeFalse();

    $fake = FirstCallerFake::activate();

    expect(FirstCallerFake::isActive())->toBeTrue()
        ->and(FirstCallerFake::getInstance())->toBe($fake)
        ->and(SecondCallerFake::isActive())->toBeFalse();

    FirstCallerFake::reset();

    expect(FirstCallerFake::isActive())->toBeFalse();
});

it('records calls for the call assertions', function () {
    $fake = FirstCallerFake::activate();

    $fake->assertNotCalled();

    promptAs(FirstCaller::class, 'one');
    promptAs(FirstCaller::class, 'two');

    $fake->assertCalled();
    $fake->assertCalledTimes(2);
    expect($fake->calls())->toBe([['prompt' => 'one'], ['prompt' => 'two']]);
});

it('fails the call assertions when they do not hold', function () {
    $fake = FirstCallerFake::activate();

    expect(fn () => $fake->assertCalled())->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertCalledTimes(1))->toThrow(AssertionFailedError::class);

    promptAs(FirstCaller::class, 'one');

    expect(fn () => $fake->assertNotCalled())->toThrow(AssertionFailedError::class);
});

it('scopes assertPrompted to the prompts of its own caller', function () {
    $first = FirstCallerFake::activate();
    $second = SecondCallerFake::activate();

    promptAs(FirstCaller::class, 'first prompt');
    promptAs(SecondCaller::class, 'second prompt');

    $first->assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'first prompt');
    $second->assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'second prompt');

    expect($first->prompts())->toHaveCount(1)
        ->and($first->prompts()[0]->agent)->toBeInstanceOf(SolarisAgent::class)
        ->and(fn () => $first->assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'second prompt'))
        ->toThrow(AssertionFailedError::class);
});

it('records the prompt even when the reply throws', function () {
    $fake = FirstCallerFake::activate();
    $fake->replyWith = new LogicException('provider down');

    try {
        promptAs(FirstCaller::class, 'failing prompt');
    } catch (LogicException) {
    }

    $fake->assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'failing prompt');
});

// --- Images and transcriptions ---

it('routes image generation to the fake of the calling class', function () {
    $fake = FirstCallerFake::activate();
    $fake->imageReply = base64_encode('first-image');

    $response = AiCallContext::run(FirstCaller::class, fn () => Image::of('a cat')->generate());

    expect($response->firstImage()->image)->toBe(base64_encode('first-image'))
        ->and($fake->calls())->toBe([['image' => 'a cat']]);
});

it('throws for image generation by a caller without a fake, and fails the test on reset', function () {
    FirstCallerFake::activate();

    expect(fn () => AiCallContext::run(SecondCaller::class, fn () => Image::of('a cat')->generate()))
        ->toThrow(RuntimeException::class, 'No Solaris fake for '.SecondCaller::class);
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.SecondCaller::class);
});

it('routes transcriptions to the fake of the calling class', function () {
    $fake = FirstCallerFake::activate();
    $fake->transcriptionReply = 'hello world';

    $response = AiCallContext::run(
        FirstCaller::class,
        fn () => Transcription::fromBase64(base64_encode('audio'), 'audio/webm')->generate(),
    );

    expect($response->text)->toBe('hello world')
        ->and($fake->calls())->toBe([['transcription' => true]]);
});
