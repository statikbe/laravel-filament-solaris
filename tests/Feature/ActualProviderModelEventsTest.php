<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Image;
use Laravel\Ai\Responses\Data\GeneratedImage;
use Laravel\Ai\Responses\Data\ImageUsage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\ImageResponse;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Tests\Fixtures\ConversationalFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ImageGenerationFormComponent;

// Real pipelines (laravel/ai's own fakes): the events report the provider and
// model the response says were used, not the requested (possibly list) value.

/** A fake text response that fails over from openai to anthropic. */
function failingOverTextResponse(array $data): Closure
{
    return function (string $prompt, Collection $attachments, $provider) use ($data) {
        if ($provider->name() === 'openai') {
            throw RateLimitedException::forProvider('openai');
        }

        return $data;
    };
}

/** Capture the invocation id laravel/ai reports for each prompted agent, keyed by prompt text. */
function captureInvocationIds(): ArrayObject
{
    $ids = new ArrayObject;

    Event::listen(AgentPrompted::class, fn (AgentPrompted $event) => $ids[$event->prompt->prompt] = $event->invocationId);

    return $ids;
}

// ── AiCaller (AiGenerator inline + queued worker) ────────────────

it('reports the provider and model actually used after a failover', function () {
    $received = [];
    Event::listen(SolarisResponseReceived::class, function (SolarisResponseReceived $e) use (&$received) {
        $received[] = $e;
    });
    $invocationIds = captureInvocationIds();
    SolarisAgent::fake(failingOverTextResponse(['title' => 'X']));

    AiGenerator::make()
        ->prompt('p')
        ->provider(['openai' => 'gpt-a', 'anthropic' => 'claude-b'])
        ->schema(fn (JsonSchemaTypeFactory $s) => ['title' => $s->string()])
        ->runInline();

    expect($received)->toHaveCount(1)
        ->and($received[0]->provider)->toBe('anthropic')
        ->and($received[0]->model)->toBe('claude-b')
        ->and($received[0]->invocationId)->not->toBeNull()
        ->and($received[0]->invocationId)->toBe($invocationIds['p']);
});

it('keeps the requested provider and model when the call fails without a response', function () {
    Event::fake([SolarisResponseFailed::class]);
    SolarisAgent::fake(fn () => throw new AiException('boom'));

    $run = fn () => AiGenerator::make()
        ->prompt('p')
        ->provider(['openai' => 'gpt-a', 'anthropic' => 'claude-b'])
        ->schema(fn (JsonSchemaTypeFactory $s) => ['title' => $s->string()])
        ->runInline();

    expect($run)->toThrow(AiException::class, 'boom');

    Event::assertDispatched(
        SolarisResponseFailed::class,
        fn (SolarisResponseFailed $e) => $e->provider === ['openai' => 'gpt-a', 'anthropic' => 'claude-b'] && $e->model === null,
    );
});

// ── SolarisAction::executeAiCall() ────────────────────────────────

it('reports the image provider and model the response names', function () {
    config()->set('filament-solaris.image_generation.default_provider', 'openai');
    config()->set('filament-solaris.image_generation.default_model', 'gpt-image-1');
    Event::fake([SolarisResponseReceived::class]);
    Image::fake([
        new ImageResponse(
            new Collection([new GeneratedImage(base64_encode('png'), 'image/png')]),
            new ImageUsage,
            new Meta('gemini', 'imagen-4'),
        ),
    ]);

    Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateImage')
        ->assertHasNoActionErrors();

    Event::assertDispatched(
        SolarisResponseReceived::class,
        fn (SolarisResponseReceived $e) => $e->provider === 'gemini' && $e->model === 'imagen-4' && $e->invocationId === null,
    );
});

it('keeps the requested image provider and model when generation fails', function () {
    config()->set('filament-solaris.image_generation.default_provider', 'openai');
    config()->set('filament-solaris.image_generation.default_model', 'gpt-image-1');
    Event::fake([SolarisResponseFailed::class]);
    Image::fake(fn () => throw new AiException('boom'));

    Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateImage');

    Event::assertDispatched(
        SolarisResponseFailed::class,
        fn (SolarisResponseFailed $e) => $e->provider === 'openai' && $e->model === 'gpt-image-1',
    );
});

it('reports the provider, model and invocation id actually used on a refinement turn', function () {
    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    $user = new User;
    $user->id = 1;
    $this->actingAs($user);

    config()->set('filament-solaris.ai.default_provider', ['openai' => 'gpt-a', 'anthropic' => 'claude-b']);

    $received = [];
    Event::listen(SolarisResponseReceived::class, function (SolarisResponseReceived $e) use (&$received) {
        $received[] = $e;
    });
    $invocationIds = captureInvocationIds();

    ConversationalSolarisAgent::fake(failingOverTextResponse(['_message' => 'ok', 'summary' => 'S']));

    Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateWithTools')
        ->call('solarisRefinePreview', 'Make it shorter');

    // [0] = initial generation (AiGenerator), [1] = refinement turn (executeAiCall); both go through AiCaller.
    expect($received)->toHaveCount(2)
        ->and($received[1]->provider)->toBe('anthropic')
        ->and($received[1]->model)->toBe('claude-b')
        ->and($received[1]->invocationId)->toBe($invocationIds['Make it shorter']);
});
