<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\Base64Document;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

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
    AiGenerator::fake(['t' => 'seam']);

    $result = conversationalGenerator()
        ->runInline();

    expect($result->data)->toBe(['t' => 'seam']);
});

// ── Continuing (spec 72) ─────────────────────────────────────────

function continuedGenerator(): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Draft a reply.')
        ->schema(fn ($schema) => ['reply' => $schema->string()])
        ->attachments([new Base64Document(base64_encode('first'), 'text/plain')])
        ->conversational();
}

function continuingUser(int $id = 1): User
{
    return (new User)->forceFill(['id' => $id]);
}

it('continues a conversation with a message and its own files', function () {
    $user = continuingUser();
    AiGenerator::fake(['_message' => 'Done.', 'reply' => 'Short.']);

    $first = continuedGenerator()->forUser($user)->runInline();
    $next = continuedGenerator()->forUser($user)->continueConversation(
        $first->conversationId,
        'Make it shorter',
        [new Base64Document(base64_encode('second'), 'text/plain')],
    );

    expect($next->data)->toBe(['_message' => 'Done.', 'reply' => 'Short.'])
        ->and($next->conversationId)->toBe($first->conversationId)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $first->conversationId)->count())->toBe(4);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Make it shorter'
        && $prompt->agent->instructions() === 'Draft a reply.'
        && $prompt->attachments->map(fn ($file): string => $file->content())->all() === ['second']);
});

it('starts a conversation when there is none to continue', function () {
    AiGenerator::fake(['reply' => 'Hi.']);

    expect(continuedGenerator()->forUser(continuingUser())->continueConversation(null, 'Say hi')->conversationId)->toBeString();
});

it('continues a conversation without a user', function () {
    AiGenerator::fake(['reply' => 'Hi.']);
    $id = continuedGenerator()->forUser(continuingUser())->runInline()->conversationId;

    $result = continuedGenerator()->forUser(null)->continueConversation($id, 'And now?');

    expect($result->data)->toBe(['reply' => 'Hi.'])
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $id)->count())->toBe(4);
});

it('sanitizes a continued answer and throws what the call throws', function () {
    AiGenerator::fake(['reply' => '<b>Hi</b>']);
    expect(continuedGenerator()->sanitize(new StripTagsSanitizer)->forUser(null)->continueConversation(null, 'x')->data['reply'])->toBe('Hi');

    AiGeneratorFake::reset();
    AiGenerator::fakeError('down');
    expect(fn () => continuedGenerator()->forUser(null)->continueConversation(null, 'x'))->toThrow(AiException::class, 'down');
});

it('does not continue a conversation on a batch run', function () {
    expect(fn () => AiGenerator::make()->forModel(SeedCategory::class)->inputRows(Rows::extract())->resultsTo(Create::records())->continueConversation(null, 'x'))
        ->toThrow(InvalidArgumentException::class, 'only supported on a single call');
});
