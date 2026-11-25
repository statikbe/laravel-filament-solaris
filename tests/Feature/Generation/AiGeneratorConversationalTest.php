<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Generation\Rows;

beforeEach(function () {
    // Persisting a conversation for a user needs laravel/ai's conversation tables.
    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }
});

function conversationalGenerator(): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Make a thing.')
        ->schema(fn (JsonSchemaTypeFactory $s) => ['t' => $s->string()])
        ->conversational();
}

it('uses the conversational agent and returns the conversation id', function () {
    ConversationalSolarisAgent::fake([['_message' => 'hi', 't' => 'x']]);

    $user = new User;
    $user->id = 1;

    $result = conversationalGenerator()->forUser($user)->runInline();

    expect($result)->toBeInstanceOf(GenerationResult::class)
        ->and($result->data['t'])->toBe('x')
        ->and($result->conversationId)->not->toBeNull();

    ConversationalSolarisAgent::assertPrompted(fn ($prompt) => $prompt->contains('Make a thing.'));
});

it('adds the _message field to the schema', function () {
    ConversationalSolarisAgent::fake([['_message' => 'hi', 't' => 'x']]);

    $result = conversationalGenerator()->runInline();

    expect($result->data)->toHaveKey('_message');

    $agent = (new ConversationalSolarisAgent)->configure('p', [], fn (JsonSchemaTypeFactory $s) => ['t' => $s->string()]);
    $schema = $agent->schema(new JsonSchemaTypeFactory);

    expect(array_keys($schema))->toBe(['_message', 't']);
});

it('works without a user', function () {
    ConversationalSolarisAgent::fake([['_message' => 'hi', 't' => 'x']]);

    expect(conversationalGenerator()->runInline()->data['t'])->toBe('x');
});

it('rejects conversational() on a batch run', function () {
    conversationalGenerator()->inputRows(Rows::generate(2))->resultsTo(Create::records())->runInline();
})->throws(InvalidArgumentException::class, 'conversational() is only supported on a single call, not on a batch run.');

it('rejects conversational() on a queued run', function () {
    conversationalGenerator()->inputRows(Rows::generate(2))->resultsTo(Create::records())->runQueued();
})->throws(InvalidArgumentException::class, 'conversational() is only supported on a single call, not on a batch run.');

it('is off by default', function () {
    SolarisAgent::fake([['t' => 'x']]);
    ConversationalSolarisAgent::fake([['_message' => 'no', 't' => 'y']]);

    $result = AiGenerator::make()
        ->prompt('p')
        ->schema(fn (JsonSchemaTypeFactory $s) => ['t' => $s->string()])
        ->runInline();

    expect($result->data)->toBe(['t' => 'x']);
});

it('ignores the agent class when the single-call seam is set', function () {
    $result = conversationalGenerator()
        ->singleResponseGenerator(fn () => ['t' => 'seam'])
        ->runInline();

    expect($result->data)->toBe(['t' => 'seam']);
});
