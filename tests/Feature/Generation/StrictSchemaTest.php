<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Request;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Prompts\Presets\SummaryPreset;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Tests\Fixtures\ConversationalFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/* Spec 73, seen from the request laravel/ai sends to OpenAI. */

beforeEach(function () {
    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });

    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('filament-solaris.batch_tracking.review.notify', false);
    config()->set('ai.default', 'openai');
    config()->set('ai.providers.openai.key', 'test');
    config()->set('ai.providers.anthropic.key', 'test');
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** OpenAI answers every call with this. */
function openAiAnswers(array $answer): void
{
    Http::fake(['api.openai.com/*' => Http::response([
        'id' => 'resp_1',
        'model' => 'gpt-test',
        'status' => 'completed',
        'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => json_encode($answer)]]]],
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])]);
}

/** Every object of a schema, with what it requires. */
function unrequiredProperties(array $schema): array
{
    $missing = array_diff(array_keys($schema['properties'] ?? []), $schema['required'] ?? []);

    foreach ([...($schema['properties'] ?? []), ...(isset($schema['items']) ? [$schema['items']] : [])] as $child) {
        $missing = [...$missing, ...unrequiredProperties($child)];
    }

    return array_values($missing);
}

/** Without the call laravel/ai makes for the title of a new conversation. @return list<array<string, mixed>> */
function structuredRequests(): array
{
    return Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->filter(fn (array $data): bool => isset($data['text']))->values()->all();
}

function strictGenerator(): AiGenerator
{
    return AiGenerator::make()->provider('openai', 'gpt-test')->prompt('Go.')
        ->forModel(SeedCategory::class)->only(['name', 'description'])
        ->forUser((new User)->forceFill(['id' => 1]))
        ->strictSchema()
        ->providerOptions(['openai' => ['reasoning' => ['effort' => 'low']], 'anthropic' => ['thinking' => ['type' => 'enabled']]]);
}

it('sends a strict schema and the provider\'s own options on every path', function (Closure $run) {
    openAiAnswers([
        '_message' => 'ok', 'name' => 'A', 'description' => null, 'summary' => 'S',
        'records' => [['_index' => 0, '_row' => 1, 'name' => 'A', 'description' => null]], 'failed' => null,
    ]);

    $run();

    $requests = structuredRequests();
    expect($requests)->not->toBeEmpty();

    foreach ($requests as $request) {
        expect($request['text']['format']['strict'])->toBeTrue()
            ->and(unrequiredProperties($request['text']['format']['schema']))->toBe([])
            ->and($request['reasoning'])->toBe(['effort' => 'low'])
            ->and($request)->not->toHaveKey('thinking');
    }
})->with([
    'a single call' => [fn () => strictGenerator()->runInline()],
    'a batch' => [fn () => strictGenerator()->inputRows(Rows::from([['a' => 1]]))->resultsTo(Create::records())->runInline()],
    'one call per row' => [fn () => strictGenerator()->inputRows(Rows::from([['a' => 1]])->onePerCall())->resultsTo(Create::records())->runInline()],
    'from scratch' => [fn () => strictGenerator()->inputRows(Rows::extract())->resultsTo(Create::records())->runInline()],
    'field metadata' => [fn () => strictGenerator()->fieldMetadata()->inputRows(Rows::extract())->resultsTo(Create::records())->runInline()],
    'the queue' => [fn () => strictGenerator()->inputRows(Rows::from([['a' => 1]]))->resultsTo(Create::records())->runQueued(Queued::make())],
    'the queue, one call per row' => [fn () => strictGenerator()->inputRows(Rows::from([['a' => 1]])->onePerCall())->resultsTo(Create::records())->runQueued()],
    'a queued staging' => [fn () => strictGenerator()->inputRows(Rows::from([['a' => 1]]))->resultsTo(Create::records())->stageQueued()],
    'a comment turn on a run rebuilt from its config' => [function () {
        $run = strictGenerator()->inputRows(Rows::from([['a' => 1]]))->resultsTo(Create::records())->stageInline();
        $run->stagedRecords()->sole()->addDraftComment('Again');
        AiGenerator::fromStagedRun($run)->forUser((new User)->forceFill(['id' => 1]))->refine($run);
        expect(structuredRequests())->toHaveCount(2);
    }],
    'a continued conversation' => [fn () => strictGenerator()->continueConversation(null, 'Shorter')],
]);

it('gives the caller the answer as without strict mode', function () {
    openAiAnswers(['name' => 'A', 'description' => null]);

    $result = strictGenerator()->runInline();

    expect($result->data)->toBe(['name' => 'A'])
        ->and($result->response->toArray())->toBe(['name' => 'A']);
});

it('keeps a column on null in strict mode, and empties it without', function (bool $strict, bool $queued) {
    $category = SeedCategory::create(['name' => 'Old', 'description' => 'Keep me']);
    openAiAnswers(['records' => [['id' => $category->id, 'name' => 'New', 'description' => null]], 'failed' => []]);

    $generator = strictGenerator()->strictSchema($strict)->inputRows(Rows::from(SeedCategory::all()))->resultsTo(Update::records());
    $queued ? $generator->runQueued() : $generator->runInline();

    expect($category->fresh())->name->toBe('New')->description->toBe($strict ? 'Keep me' : null);
})->with([true, false])->with([true, false]);

it('keeps a column on a null value with field metadata, strict or not', function (bool $strict, bool $queued, mixed $answer) {
    $category = SeedCategory::create(['name' => 'Old', 'description' => 'Keep me']);
    openAiAnswers(['records' => [['id' => $category->id, 'name' => ['value' => 'New', 'evidence' => 'verbatim'], 'description' => $answer]], 'failed' => []]);

    $generator = strictGenerator()->strictSchema($strict)->fieldMetadata()->inputRows(Rows::from(SeedCategory::all()))->resultsTo(Update::records());
    $queued ? $generator->runQueued() : $generator->runInline();

    expect($category->fresh())->name->toBe('New')->description->toBe('Keep me');
})->with([true, false])->with([true, false])->with(['no envelope' => [null], 'an empty one' => [['value' => null, 'evidence' => 'derived']]]);

it('still writes a null with metadata on a created record and to a handler', function () {
    openAiAnswers(['records' => [['_index' => 0, 'name' => ['value' => 'A', 'evidence' => 'verbatim'], 'description' => null]], 'failed' => []]);
    $received = null;

    strictGenerator()->strictSchema(false)->fieldMetadata()->inputRows(Rows::from([['a' => 1]]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received = $row->output;
        }))
        ->runInline();

    expect($received)->toBe(['name' => 'A', 'description' => null]);
});

it('is off by default, and takes the default from the config', function () {
    openAiAnswers(['name' => 'A']);
    $generator = fn (): AiGenerator => AiGenerator::make()->provider('openai', 'gpt-test')->prompt('Go.')
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['name' => $s->string()->required()]);

    $generator()->runInline();
    config()->set('filament-solaris.ai.default_strict_schema', true);
    $generator()->runInline();
    $generator()->strictSchema(false)->runInline();

    expect(Http::recorded()->map(fn (array $pair): bool => $pair[0]['text']['format']['strict'])->all())->toBe([false, true, false]);
});

it('sends only the options of the provider that answers after a failover', function () {
    Http::fake([
        'api.openai.com/*' => Http::response([], 503),
        'api.anthropic.com/*' => Http::response(['id' => 'm', 'model' => 'claude-test', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"name":"A"}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]),
    ]);

    strictGenerator()
        ->provider(['openai' => 'gpt-test', 'anthropic' => 'claude-test'])
        ->providerOptions(['openai' => ['reasoning' => ['effort' => 'low']], 'anthropic' => ['service_tier' => 'auto']])
        ->runInline();

    $request = Http::recorded()->last()[0];
    expect($request->url())->toContain('anthropic')
        ->and($request['service_tier'])->toBe('auto')
        ->and($request->data())->not->toHaveKey('reasoning');
});

it('runs the chat of a form action strictly', function () {
    config()->set('filament-solaris.ai.default_strict_schema', true);
    openAiAnswers(['_message' => null, 'summary' => 'S']);

    $component = Livewire::test(ConversationalFormComponent::class)
        ->fillForm(['title' => 'T', 'body' => 'B'])
        ->callAction('generateSummary')
        ->call('solarisRefinePreview', 'Shorter');

    expect(Http::recorded())->toHaveCount(2)
        ->and(Http::recorded()->every(fn (array $pair): bool => $pair[0]['text']['format']['strict']))->toBeTrue()
        // A message the AI left out gets the default one.
        ->and($component->get('solarisPreviewData.messages.2.content'))->toBe(filament_solaris_trans('conversation.refined_message'));
});

it('keeps both settings when other options are set later', function () {
    openAiAnswers(['name' => 'A']);

    strictGenerator()->options(new GenerationOptions(maxTokens: 50))->runInline();

    Http::assertSent(fn (Request $request): bool => $request['text']['format']['strict'] && $request['max_output_tokens'] === 50 && $request['reasoning'] === ['effort' => 'low']);
});

it('refuses provider options it cannot pass on', function (array $options, string $message) {
    expect(fn () => AiGenerator::make()->providerOptions($options))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not by provider' => [['reasoning' => ['effort' => 'low']], '`reasoning` is not a laravel/ai driver'],
    'no list of options' => [['openai' => 'low'], '`openai` is not a laravel/ai driver (or'],
    'a closure' => [['openai' => ['x' => fn () => 1]], 'openai.x is a Closure'],
]);

it('sends the options of an OpenAI-compatible connection, by its name or its driver', function (string $key, bool $sent) {
    config()->set('ai.providers.together', ['driver' => 'openai-compatible', 'name' => 'together', 'key' => 'test', 'url' => 'https://together.test/v1']);
    config()->set('ai.providers.other', ['driver' => 'openai-compatible', 'name' => 'other', 'key' => 'test', 'url' => 'https://other.test/v1']);
    Http::fake(['*' => Http::response(['id' => 'x', 'model' => 'm', 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '{"name":"A"}']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);

    AiGenerator::make()->provider('together', 'm')->prompt('Go.')
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['name' => $s->string()->required()])
        ->providerOptions([$key => ['top_k' => 5]])
        ->runInline();

    expect(array_key_exists('top_k', Http::recorded()->first()[0]->data()))->toBe($sent);
})->with([['together', true], ['openai-compatible', true], ['other', false]]);

it('lets a comment empty a field, but leaves one alone that had no value', function (bool $metadata, ?string $current, bool $emptied) {
    $field = fn (?string $value): mixed => $metadata && $value !== null ? ['value' => $value, 'evidence' => 'derived'] : $value;
    $response = fn (?string $description): array => ['id' => 'r', 'model' => 'm', 'status' => 'completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => json_encode([
        'records' => [['_index' => 0, '_row' => 1, 'name' => $field('A'), 'description' => $field($description)]], 'failed' => null, '_message' => null,
    ])]]]]];
    Http::fakeSequence('api.openai.com/*')->push($response($current))->whenEmpty(Http::response($response(null)));

    $generator = strictGenerator()->inputRows(Rows::from([['a' => 1]]))->resultsTo(Create::records());
    $metadata && $generator->fieldMetadata();
    $run = $generator->stageInline();
    $run->stagedRecords()->sole()->addDraftComment('Remove the description');
    $generator->refine($run);

    $proposed = $run->stagedRecords()->sole()->proposed;
    expect(array_key_exists('description', $proposed))->toBe($emptied)
        ->and($proposed['description'] ?? null)->toBeNull();
})->with([false, true])->with(['it had a value' => ['Old text', true], 'it had none' => [null, false]]);

it('accepts a driver of the app\'s own', function () {
    config()->set('ai.providers.house', ['driver' => 'house-llm']);

    expect(AiGenerator::make()->providerOptions(['house-llm' => ['a' => 1]]))->toBeInstanceOf(AiGenerator::class);
});

it('reads a job stored without the settings as off', function () {
    $properties = get_object_vars(makeRunConfig('run-1'));
    unset($properties['strictSchema'], $properties['providerOptions']);
    $old = 'O:'.strlen(BatchRunConfig::class).':"'.BatchRunConfig::class.'"'.substr(serialize($properties), 1);

    expect(unserialize($old)->generationOptions())->strictSchema->toBeFalse()->providerOptions->toBe([]);
});

it('resolves strict schemas on an action: itself, its preset, the preset\'s config, the default', function () {
    $resolve = function (?bool $action, ?bool $preset, ?bool $presetConfig, bool $default): ?bool {
        config()->set('filament-solaris.ai.default_strict_schema', $default);
        config()->set('filament-solaris.preset_providers', [SummaryPreset::class => array_filter(['strict_schema' => $presetConfig], fn ($v) => $v !== null)]);
        $instance = AiFormAction::make('x')->preset(SummaryPreset::make()->strictSchema($preset));
        $instance = $action === null ? $instance : $instance->strictSchema(fn (): bool => $action);

        return (new ReflectionMethod($instance, 'resolveGenerationOptions'))->invoke($instance)->strictSchema;
    };

    expect($resolve(false, true, true, true))->toBeFalse()
        ->and($resolve(null, true, false, false))->toBeTrue()
        ->and($resolve(null, null, true, false))->toBeTrue()
        ->and($resolve(null, null, null, true))->toBeTrue()
        ->and($resolve(null, null, null, false))->toBeFalse();
});

it('passes both settings from a generate action on', function () {
    $action = AiGenerateAction::make('x')->strictSchema()->providerOptions(fn (): array => ['openai' => ['a' => 1]]);

    expect((new ReflectionMethod($action, 'resolveGenerationOptions'))->invoke($action))
        ->strictSchema->toBeTrue()
        ->providerOptions->toBe(['openai' => ['a' => 1]]);
});

it('takes the default from the plugin', function () {
    $plugin = FilamentSolarisPlugin::make()->defaultStrictSchema()->presetProvider(SummaryPreset::class, strictSchema: false);

    expect($plugin->getOverride('ai.default_strict_schema'))->toBeTrue();
});
