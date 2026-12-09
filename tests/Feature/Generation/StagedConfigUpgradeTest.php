<?php

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/**
 * A run staged by an older version stored its config without properties added
 * since (spec 61's fieldMetadata): reading it must give their defaults, not crash.
 */
beforeEach(function () {
    Sleep::fake();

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
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** Drop a (null) property from a serialized object of `$class`, as if the class did not have it yet. */
function withoutSerializedProperty(string $serialized, string $class, string $property): string
{
    $entry = 's:'.strlen($property).':"'.$property.'";N;';
    expect($serialized)->toContain($entry);

    $serialized = str_replace($entry, '', $serialized);
    $header = 'O:'.strlen($class).':"'.$class.'":';

    return preg_replace_callback(
        '/'.preg_quote($header, '/').'(\d+):/',
        fn (array $m): string => $header.((int) $m[1] - 1).':',
        $serialized,
        1,
    );
}

function stagedRunWithOldConfig(): SolarisBatchRun
{
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();

    AiGeneratorFake::reset();

    $serialized = serialize(Crypt::decrypt($run->meta['review']['config']));
    $serialized = withoutSerializedProperty($serialized, BatchRunConfig::class, 'fieldMetadata');
    $serialized = withoutSerializedProperty($serialized, StagedRunConfig::class, 'fieldMetadataInstructions');

    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'config' => Crypt::encryptString($serialized)]]]);

    return $run->fresh();
}

it('reads a run config stored before field metadata as one without metadata', function () {
    $run = stagedRunWithOldConfig();

    expect(AiGenerator::stagedFieldMetadata($run))->toBeNull()
        ->and(AiGenerator::fromStagedRun($run)->getFieldMetadata())->toBeNull();
});

it('fills a property missing from an older payload with its default', function () {
    $config = unserialize(withoutSerializedProperty(
        serialize(Crypt::decrypt(stagedRunWithOldConfigRaw())),
        BatchRunConfig::class,
        'fieldMetadata',
    ));

    expect($config->run->fieldMetadata)->toBeNull();
});

function stagedRunWithOldConfigRaw(): string
{
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();

    AiGeneratorFake::reset();

    return $run->meta['review']['config'];
}
