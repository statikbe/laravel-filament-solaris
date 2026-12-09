<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\GenerateFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterChunkWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingAfterWritten::reset();
    RecordingAfterChunkWritten::reset();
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
});

it('runs afterWritten for each record of a sourced createRecords run', function () {
    AiGenerateAction::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a'], ['_index' => 1, 'name' => 'B', 'slug' => 'b']], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('hookedImport');

    expect(RecordingAfterWritten::$received)->toHaveCount(2)
        ->and(RecordingAfterWritten::$received[0]->model->name)->toBe('A');
});

it('runs afterChunkWritten on an updateRecords batch run', function () {
    $one = SeedCategory::create(['name' => 'x', 'slug' => 'x']);
    $two = SeedCategory::create(['name' => 'y', 'slug' => 'y']);

    AiGenerateAction::fakeEach([
        ['records' => [['id' => $one->id, 'name' => 'X2', 'slug' => 'x2'], ['id' => $two->id, 'name' => 'Y2', 'slug' => 'y2']], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('hookedChunkUpdate');

    expect(RecordingAfterChunkWritten::$received)->toHaveCount(1)
        ->and(RecordingAfterChunkWritten::$received[0])->toHaveCount(2);
});

it('runs afterWritten on a from-scratch createRecords run', function () {
    AiGenerateAction::fake([
        'records' => [['_index' => 0, 'name' => 'P1', 'slug' => 'p1'], ['_index' => 1, 'name' => 'P2', 'slug' => 'p2']],
        'failed' => [],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('hookedFromScratch');

    expect(RecordingAfterWritten::$received)->toHaveCount(2);
});

it('requires a write terminal for write hooks', function () {
    AiGenerateAction::fake(['records' => []]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('hookWithoutTerminal'))
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->afterWritten()/->afterChunkWritten() require ->createRecords() or ->updateRecords().');
});

it('rejects a closure hook on a queued action', function () {
    AiGenerateAction::fakeEach([['records' => [], 'failed' => []]]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('queuedClosureHook'))
        ->toThrow(RuntimeException::class, 'cannot serialise a closure afterWritten hook');
});

it('forwards field metadata to a records run: plain values written, metadata on afterWritten', function () {
    AiGenerateAction::fake(['records' => [
        ['_index' => 0, 'name' => ['value' => 'A', 'evidence' => 'verbatim'], 'slug' => ['value' => 'a', 'evidence' => 'derived']],
        ['_index' => 1, 'name' => ['value' => 'B', 'evidence' => 'derived'], 'slug' => ['value' => 'b', 'evidence' => 'derived']],
    ], 'failed' => []]);

    Livewire::test(GenerateFormComponent::class)->callAction('metadataImport');

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B'])
        ->and(RecordingAfterWritten::$received[0]->metadata)->toBe(['name' => ['evidence' => 'verbatim'], 'slug' => ['evidence' => 'derived']]);
    AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Rate every value.')
        && array_keys($prompt->agent->schema(new JsonSchemaTypeFactory)['records']->toArray()['items']['properties']['name']['properties']) === ['value', 'evidence']);
});

it('forwards field metadata to a from-scratch run', function () {
    AiGenerateAction::fake(['records' => [
        ['_index' => 0, 'name' => ['value' => 'P', 'evidence' => 'derived'], 'slug' => ['value' => 'p', 'evidence' => 'derived']],
    ], 'failed' => []]);

    Livewire::test(GenerateFormComponent::class)->callAction('metadataFromScratch');

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['P'])
        ->and(RecordingAfterWritten::$received[0]->metadata)->toBe(['name' => ['evidence' => 'derived'], 'slug' => ['evidence' => 'derived']]);
});
