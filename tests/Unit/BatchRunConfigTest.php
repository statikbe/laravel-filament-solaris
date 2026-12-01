<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterChunkWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;

it('is constructible from scalars and survives php serialize() round-trip', function () {
    $config = new BatchRunConfig(
        actionName: 'importCategories',
        modelClass: 'App\\Models\\Category',
        onlyColumns: ['name', 'slug'],
        exceptColumns: [],
        columnHints: ['slug' => 'kebab-case'],
        columnEnums: [],
        identifierKey: '_index',
        writeTerminal: 'create',
        provider: 'openai',
        model: 'gpt-4o',
        timeout: 120,
        runId: 'run-123',
        temperature: 0.4,
        maxTokens: null,
        maxSteps: null,
        topP: null,
    );

    $restored = unserialize(serialize($config));

    expect($restored)->toEqual($config)
        ->and($restored->identifierKey)->toBe('_index')
        ->and($restored->runId)->toBe('run-123');
});

it('carries afterWritten / afterChunkWritten class-strings (default null) through serialize()', function () {
    $args = [
        'actionName' => 'a', 'modelClass' => null, 'onlyColumns' => [], 'exceptColumns' => [],
        'columnHints' => [], 'columnEnums' => [], 'identifierKey' => '_index', 'writeTerminal' => 'create',
        'provider' => null, 'model' => null, 'timeout' => null, 'runId' => 'run-1',
        'temperature' => null, 'maxTokens' => null, 'maxSteps' => null, 'topP' => null,
    ];

    $default = new BatchRunConfig(...$args);
    $withHooks = unserialize(serialize(new BatchRunConfig(
        ...$args,
        afterWritten: RecordingAfterWritten::class,
        afterChunkWritten: RecordingAfterChunkWritten::class,
    )));

    expect($default->afterWritten)->toBeNull()
        ->and($default->afterChunkWritten)->toBeNull()
        ->and($withHooks->afterWritten)->toBe(RecordingAfterWritten::class)
        ->and($withHooks->afterChunkWritten)->toBe(RecordingAfterChunkWritten::class);
});

it('carries the handler, custom schema and userInput (defaulted) through serialize()', function () {
    $args = [
        'actionName' => 'a', 'modelClass' => null, 'onlyColumns' => [], 'exceptColumns' => [],
        'columnHints' => [], 'columnEnums' => [], 'identifierKey' => '_index', 'writeTerminal' => null,
        'provider' => null, 'model' => null, 'timeout' => null, 'runId' => 'run-1',
        'temperature' => null, 'maxTokens' => null, 'maxSteps' => null, 'topP' => null,
    ];

    $default = new BatchRunConfig(...$args);

    $factory = new JsonSchemaTypeFactory;
    $schema = [
        'verdict' => $factory->string()->required(),
        'score' => $factory->integer()->min(0)->max(10),
    ];

    $restored = unserialize(serialize(new BatchRunConfig(
        ...$args,
        handler: RecordingChunkHandler::class,
        handlerPerChunk: true,
        customSchema: $schema,
        userInput: ['tone' => 'dry'],
    )));

    $toJson = fn (array $map): string => json_encode(array_map(fn ($type) => $type->toArray(), $map));

    expect($default->handler)->toBeNull()
        ->and($default->handlerPerChunk)->toBeFalse()
        ->and($default->customSchema)->toBeNull()
        ->and($default->userInput)->toBe([])
        ->and($restored->handler)->toBe(RecordingChunkHandler::class)
        ->and($restored->handlerPerChunk)->toBeTrue()
        ->and($restored->userInput)->toBe(['tone' => 'dry'])
        ->and($toJson($restored->customSchema))->toBe($toJson($schema));
});

it('carries the onePerCall flag (default false) through serialize()', function () {
    $args = [
        'actionName' => 'a', 'modelClass' => null, 'onlyColumns' => [], 'exceptColumns' => [],
        'columnHints' => [], 'columnEnums' => [], 'identifierKey' => '_index', 'writeTerminal' => null,
        'provider' => null, 'model' => null, 'timeout' => null, 'runId' => 'run-1',
        'temperature' => null, 'maxTokens' => null, 'maxSteps' => null, 'topP' => null,
    ];

    expect((new BatchRunConfig(...$args))->onePerCall)->toBeFalse()
        ->and(unserialize(serialize(new BatchRunConfig(...$args, onePerCall: true)))->onePerCall)->toBeTrue();
});

it('carries queue, connection and throttle (defaults none) through serialize()', function () {
    $args = [
        'actionName' => 'a', 'modelClass' => null, 'onlyColumns' => [], 'exceptColumns' => [],
        'columnHints' => [], 'columnEnums' => [], 'identifierKey' => '_index', 'writeTerminal' => 'create',
        'provider' => null, 'model' => null, 'timeout' => null, 'runId' => 'run-1',
        'temperature' => null, 'maxTokens' => null, 'maxSteps' => null, 'topP' => null,
    ];

    $default = new BatchRunConfig(...$args);
    $set = unserialize(serialize(new BatchRunConfig(...$args, queue: 'ai', connection: 'redis', throttlePerMinute: 20, throttleKey: 'openai', throttleWindowMinutes: 90)));

    expect($default->queue)->toBeNull()
        ->and($default->connection)->toBeNull()
        ->and($default->throttlePerMinute)->toBeNull()
        ->and($default->throttleKey)->toBe('solaris')
        ->and($default->throttleWindowMinutes)->toBeNull()
        ->and($set->throttleWindowMinutes)->toBe(90)
        ->and($set->queue)->toBe('ai')
        ->and($set->connection)->toBe('redis')
        ->and($set->throttlePerMinute)->toBe(20)
        ->and($set->throttleKey)->toBe('openai');
});

it('carries the AI retry settings (default off) through serialize(), and an older payload restores them off', function () {
    $args = [
        'actionName' => 'a', 'modelClass' => null, 'onlyColumns' => [], 'exceptColumns' => [],
        'columnHints' => [], 'columnEnums' => [], 'identifierKey' => '_index', 'writeTerminal' => 'create',
        'provider' => null, 'model' => null, 'timeout' => null, 'runId' => 'run-1',
        'temperature' => null, 'maxTokens' => null, 'maxSteps' => null, 'topP' => null,
    ];

    $default = new BatchRunConfig(...$args);
    $set = unserialize(serialize(new BatchRunConfig(...$args, aiRetries: 3, aiBackoff: [1, 2])));

    $properties = get_object_vars($set);
    unset($properties['aiRetries'], $properties['aiBackoff']);
    $body = implode('', array_map(fn (string $name): string => serialize($name).serialize($properties[$name]), array_keys($properties)));
    $old = unserialize('O:'.strlen(BatchRunConfig::class).':"'.BatchRunConfig::class.'":'.count($properties).':{'.$body.'}');

    expect($default->aiRetries)->toBe(0)
        ->and($default->aiBackoff)->toBe([5, 30, 120])
        ->and($set->aiRetries)->toBe(3)
        ->and($set->aiBackoff)->toBe([1, 2])
        ->and($old->aiRetries)->toBe(0)
        ->and($old->aiBackoff)->toBe([5, 30, 120]);
});

it('carries collectResults (default off) through serialize(), and an older payload restores it off', function () {
    $args = [
        'actionName' => 'a', 'modelClass' => null, 'onlyColumns' => [], 'exceptColumns' => [],
        'columnHints' => [], 'columnEnums' => [], 'identifierKey' => '_index', 'writeTerminal' => 'create',
        'provider' => null, 'model' => null, 'timeout' => null, 'runId' => 'run-1',
        'temperature' => null, 'maxTokens' => null, 'maxSteps' => null, 'topP' => null,
    ];

    $default = new BatchRunConfig(...$args);
    $set = unserialize(serialize(new BatchRunConfig(...$args, collectResults: true)));

    $properties = get_object_vars($set);
    unset($properties['collectResults']);
    $body = implode('', array_map(fn (string $name): string => serialize($name).serialize($properties[$name]), array_keys($properties)));
    $old = unserialize('O:'.strlen(BatchRunConfig::class).':"'.BatchRunConfig::class.'":'.count($properties).':{'.$body.'}');

    expect($default->collectResults)->toBeFalse()
        ->and($set->collectResults)->toBeTrue()
        ->and($old->collectResults)->toBeFalse();
});
