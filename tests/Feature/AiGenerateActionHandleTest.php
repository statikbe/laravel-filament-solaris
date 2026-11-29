<?php

use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\GenerateFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingRowHandler::reset();
    GenerateFormComponent::$handled = [];
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug');
        $table->timestamps();
    });
});

afterEach(function () {
    AiGenerateActionFake::reset();
    GenerateFormComponent::$handled = [];
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

it('runs handleUsing per row when sourceRecords is set', function () {
    AiGenerateAction::fakeEach([
        ['records' => [
            ['_index' => 0, 'plausible' => false, 'reason' => 'Too tall'],
            ['_index' => 1, 'plausible' => false, 'reason' => 'Too old'],
        ], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('rowHandler');

    $handled = GenerateFormComponent::$handled;

    expect($handled)->toHaveCount(2)
        ->and($handled[0])->toBeInstanceOf(RowResult::class)
        ->and($handled[0]->output)->toBe(['plausible' => false, 'reason' => 'Too tall'])
        ->and($handled[0]->source)->toBe(['label' => 'Height', 'value' => '3m'])
        ->and($handled[1]->index)->toBe(1)
        ->and($handled[1]->output['reason'])->toBe('Too old');
});

it('injects output, source, attachments and userInput', function () {
    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'plausible' => true, 'reason' => 'Fine']], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)
        ->callAction('rowHandlerInjections', data: ['note' => 'check units']);

    $handled = GenerateFormComponent::$handled;

    expect($handled)->toHaveCount(1)
        ->and($handled[0]['output'])->toBe(['plausible' => true, 'reason' => 'Fine'])
        ->and($handled[0]['source'])->toBe(['label' => 'Height', 'value' => '3m'])
        ->and($handled[0]['attachments'])->toBe([])
        ->and($handled[0]['userInput'])->toMatchArray(['note' => 'check units'])
        ->and($handled[0]['anything'])->toBeInstanceOf(RowResult::class)
        ->and($handled[0]['anything']->output)->toBe($handled[0]['output']);
});

it('runs a class handler queued', function () {
    // A queued run is always tracked and dispatched as a Bus batch.
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
    config()->set('queue.default', 'sync');

    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'plausible' => true], ['_index' => 1, 'plausible' => false]], 'failed' => []],
        ['records' => [['_index' => 0, 'plausible' => true]], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('queuedRowHandler');

    expect(RecordingRowHandler::$received)->toHaveCount(3)
        ->and(RecordingRowHandler::$received[1]->output)->toBe(['plausible' => false])
        ->and(array_map(fn (RowResult $row) => $row->index, RecordingRowHandler::$received))->toBe([0, 1, 2]);
});

it('surfaces the generator closure-handler error on a queued action', function () {
    AiGenerateAction::fakeEach([['records' => [], 'failed' => []]]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('queuedClosureRowHandler'))
        ->toThrow(RuntimeException::class, 'cannot serialise a closure handler to the worker');
});

it('runs handleChunkUsing per chunk', function () {
    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A2', 'slug' => 'a2'], ['_index' => 1, 'name' => 'B2', 'slug' => 'b2']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C2', 'slug' => 'c2']], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('chunkHandler');

    $handled = GenerateFormComponent::$handled;

    expect($handled)->toHaveCount(2)
        ->and($handled[0]['rows'])->toHaveCount(2)
        ->and($handled[0]['rows'][0])->toBeInstanceOf(RowResult::class)
        ->and($handled[0]['rows'][1]->output)->toBe(['name' => 'B2', 'slug' => 'b2'])
        ->and($handled[1]['rows'])->toHaveCount(1)
        ->and($handled[1]['rows'][0]->index)->toBe(2)
        ->and($handled[0]['userInput'])->toBeArray();
});

it('rejects a class-string handleUsing without sourceRecords', function () {
    AiGenerateAction::fake(['plausible' => true]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('classRowHandlerWithoutSource'))
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->handleUsing(class-string) needs ->sourceRecords(); a single call takes a Closure.');
});

it('rejects handleChunkUsing without sourceRecords', function () {
    AiGenerateAction::fake(['plausible' => true]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('chunkHandlerWithoutSource'))
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->handleChunkUsing() needs ->sourceRecords().');
});

it('keeps handler and write terminals mutually exclusive', function (string $action) {
    AiGenerateAction::fake(['records' => []]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction($action))
        ->toThrow(RuntimeException::class, 'mutually exclusive');
})->with(['rowAndChunkHandler', 'chunkHandlerAndCreate']);

it('still rejects afterWritten with a handler', function () {
    AiGenerateAction::fake(['records' => []]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('rowHandlerWithAfterWritten'))
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->afterWritten()/->afterChunkWritten() require ->createRecords() or ->updateRecords().');
});

it('still rejects a $row closure parameter', function () {
    AiGenerateAction::fake(['records' => []]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('rowHandlerRowParam'))
        ->toThrow(LogicException::class, 'must declare `$rows` (plural), not `$row`');
});

it('records per-row handled rows on the fake', function () {
    AiGenerateAction::fakeEach([
        ['records' => [
            ['_index' => 0, 'plausible' => false, 'reason' => 'Too tall'],
            ['_index' => 1, 'plausible' => true, 'reason' => 'Fine'],
        ], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('rowHandler');

    AiGenerateAction::assertRowsHandled(function (array $rows) {
        expect($rows)->toHaveCount(2)
            ->and($rows[0])->toBeInstanceOf(RowResult::class)
            ->and($rows[1]->output['reason'])->toBe('Fine');
    });

    AiGenerateAction::assertHandledWith(fn ($payload) => expect($payload)->toBeInstanceOf(RowResult::class));
});

it('records per-chunk handled rows on the fake', function () {
    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A2', 'slug' => 'a2'], ['_index' => 1, 'name' => 'B2', 'slug' => 'b2']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C2', 'slug' => 'c2']], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('chunkHandler');

    AiGenerateAction::assertRowsHandled(fn (array $rows) => expect($rows)->toHaveCount(3));
});
