<?php

use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterChunkWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;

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
