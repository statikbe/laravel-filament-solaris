<?php

use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * "Old" payloads are built the way PHP writes them: an `O:<len>:"<class>":<n>:{…}`
 * string whose entries are `serialize(name).serialize(value)` pairs. We start from
 * a current instance's properties (the config's public properties, the job's
 * __serialize() array), drop every key added since 0.4.1, and write that subset
 * back in the same format — exactly what a worker would read from a job queued
 * by 0.4.1.
 */

/** @param  array<string, string>  $serializedEntries  property name => already serialized value */
function serializedObject(string $class, array $serializedEntries): string
{
    $body = '';

    foreach ($serializedEntries as $name => $serializedValue) {
        $body .= serialize($name).$serializedValue;
    }

    return 'O:'.strlen($class).':"'.$class.'":'.count($serializedEntries).':{'.$body.'}';
}

/** The 0.4.1 BatchRunConfig shape: every property up to and including `sanitizers`. */
function oldConfigPayload(BatchRunConfig $config): string
{
    $properties = get_object_vars($config);
    $old = array_slice($properties, 0, array_search('sanitizers', array_keys($properties), true) + 1, true);

    return serializedObject(BatchRunConfig::class, array_map(serialize(...), $old));
}

/** A ProcessChunkJob payload without the post-0.4.1 job properties, carrying a 0.4.1 config. */
function oldJobPayload(ProcessChunkJob $job, ?string $configPayload = null): string
{
    $values = $job->__serialize();
    $private = "\0".ProcessChunkJob::class."\0";

    unset(
        $values['chunkOffset'],
        $values['rowAttachments'],
        $values['maxExceptions'],
        $values[$private.'markerId'],
        $values[$private.'retryUntilTimestamp'],
    );

    $entries = array_map(serialize(...), $values);
    $entries['config'] = $configPayload ?? oldConfigPayload($job->config);

    return serializedObject(ProcessChunkJob::class, $entries);
}

beforeEach(function () {
    AiGenerateActionFake::reset();
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug');
        $table->timestamps();
    });
});

afterEach(function () {
    AiGenerateActionFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

it('unserialises a 0.4.1-shaped BatchRunConfig with defaults', function () {
    $payload = oldConfigPayload(makeRunConfig('run-1'));

    expect($payload)->not->toContain('afterWritten')->not->toContain('throttleKey');

    $config = unserialize($payload);

    expect($config)->toBeInstanceOf(BatchRunConfig::class)
        ->and($config->actionName)->toBe('importCategories')
        ->and($config->runId)->toBe('run-1')
        ->and($config->sanitizers)->toBeNull()
        ->and($config->afterWritten)->toBeNull()
        ->and($config->afterChunkWritten)->toBeNull()
        ->and($config->handler)->toBeNull()
        ->and($config->handlerPerChunk)->toBeFalse()
        ->and($config->customSchema)->toBeNull()
        ->and($config->userInput)->toBe([])
        ->and($config->onePerCall)->toBeFalse()
        ->and($config->queue)->toBeNull()
        ->and($config->connection)->toBeNull()
        ->and($config->throttlePerMinute)->toBeNull()
        ->and($config->throttleKey)->toBe('solaris');
});

it('round-trips a current BatchRunConfig unchanged', function () {
    $config = new BatchRunConfig(...[
        ...get_object_vars(makeRunConfig('run-1')),
        'handlerPerChunk' => true,
        'userInput' => ['tone' => 'formal'],
        'onePerCall' => true,
        'queue' => 'ai',
        'connection' => 'redis',
        'throttlePerMinute' => 5,
        'throttleKey' => 'tenant-1',
    ]);

    expect(unserialize(serialize($config)))->toEqual($config);
});

it('unserialises an old ProcessChunkJob and runs it', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $current = new ProcessChunkJob(makeRunConfig($run->id), 'Create the records below.', [['_index' => 0, 'name' => 'A']]);

    $payload = oldJobPayload($current);

    expect($payload)->not->toContain('chunkOffset')->not->toContain('markerId');

    /** @var ProcessChunkJob $job */
    $job = unserialize($payload);

    expect($job->chunkOffset)->toBe(0)
        ->and($job->rowAttachments)->toBe([])
        ->and($job->attachments)->toBe([])
        ->and($job->markerId())->toBeString()->not->toBeEmpty()
        ->and($job->retryUntil())->toBeNull()
        ->and($job->maxExceptions)->toBeNull()
        ->and($job->middleware())->toBe([]);

    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a']], 'failed' => []]]);
    $job->handle();

    expect(SeedCategory::where('name', 'A')->count())->toBe(1)
        ->and($run->refresh()->succeeded)->toBe(1);
});

it('recomputes the retry window for a throttled payload that lacks it', function () {
    $this->travelTo(now()->startOfMinute());
    config()->set('filament-solaris.batch_tracking.queue.throttle_window', 60);

    $config = new BatchRunConfig(...[...get_object_vars(makeRunConfig('run-1')), 'throttlePerMinute' => 10]);
    $current = new ProcessChunkJob($config, 'Prompt', [['_index' => 0, 'name' => 'A']]);

    /** @var ProcessChunkJob $job */
    $job = unserialize(oldJobPayload($current, serialize($config)));

    expect($job->retryUntil()?->getTimestamp())->toBe(now()->addMinutes(60)->getTimestamp())
        ->and($job->maxExceptions)->toBe(1);
});

it('keeps the marker id and retry window across a serialize round trip', function () {
    $config = new BatchRunConfig(...[...get_object_vars(makeRunConfig('run-1')), 'throttlePerMinute' => 10]);
    $job = new ProcessChunkJob($config, 'Prompt', [['_index' => 0, 'name' => 'A']], chunkOffset: 3);

    $this->travel(5)->minutes();

    /** @var ProcessChunkJob $restored */
    $restored = unserialize(serialize($job));

    expect($restored->markerId())->toBe($job->markerId())
        ->and($restored->retryUntil()?->getTimestamp())->toBe($job->retryUntil()?->getTimestamp())
        ->and($restored->chunkOffset)->toBe(3)
        ->and($restored->maxExceptions)->toBe(1);
});

it('gives every unserialise of the same old payload the same marker id', function () {
    $run = SolarisBatchRun::create(['action_name' => 'importCategories', 'status' => BatchRunStatus::Processing, 'total' => 1]);
    $current = new ProcessChunkJob(makeRunConfig($run->id), 'Create the records below.', [['_index' => 0, 'name' => 'A']]);

    $payload = oldJobPayload($current);

    expect(unserialize($payload)->markerId())->toBe(unserialize($payload)->markerId());
});
