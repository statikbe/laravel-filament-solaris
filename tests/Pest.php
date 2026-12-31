<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Files\File;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunConfig;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/** A JPEG header, so a disk that looks at the contents also says image/jpeg. */
const JPEG_CONTENTS = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

/**
 * The package migration files in the order an app runs them: the `create_*`
 * tables first, then the migrations that alter them (e.g. the add-column ones).
 * A plain glob would sort `add_*` before the table it alters.
 *
 * @return array<int, string>
 */
function solarisMigrationFiles(): array
{
    $files = glob(dirname(__DIR__).'/database/migrations/*.php') ?: [];

    usort($files, fn (string $a, string $b): int => [! str_starts_with(basename($a), 'create_'), $a]
        <=> [! str_starts_with(basename($b), 'create_'), $b]);

    return $files;
}

/**
 * Build a serializable BatchRunConfig for the queued-runner tests. Shared so
 * both QueuedRunnerTest and QueuedSingleCallTest can use it in isolation.
 */
function makeRunConfig(string $runId, string $writeTerminal = 'create', string $identifierKey = '_index'): BatchRunConfig
{
    return new BatchRunConfig(
        actionName: 'importCategories',
        modelClass: SeedCategory::class,
        onlyColumns: [], exceptColumns: [], columnHints: [], columnEnums: [],
        identifierKey: $identifierKey,
        writeTerminal: $writeTerminal,
        provider: null, model: null, timeout: null,
        runId: $runId,
        temperature: null, maxTokens: null, maxSteps: null, topP: null,
        actionClass: 'App\\Actions\\ImportCategories',
    );
}

/**
 * The meta SolarisBatchRun::start() writes, for tests that create a run row directly.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function runMeta(array $overrides = []): array
{
    return [
        'userInput' => [],
        'completionHandlers' => [],
        'attach_failure_report' => true,
        'collect_results' => false,
        'completionMessage' => null,
        ...$overrides,
    ];
}

/**
 * Put files in a staged run's encrypted config as they are, contents included,
 * like 0.5 did with uploads.
 *
 * @param  array<int, File>  $files
 */
function putFilesInRunConfig(SolarisBatchRun $run, array $files): void
{
    $meta = $run->meta;
    $config = Crypt::decrypt($meta['review']['config']);
    $attachments = array_map(fn (File $file): array => $file->toArray(), $files);
    $meta['review']['config'] = Crypt::encrypt(new StagedRunConfig(...[...get_object_vars($config), 'attachments' => $attachments]));
    $run->update(['meta' => $meta]);
}

function createTempUploadedFile(string $originalName, string $mimeType, string $contents): TemporaryUploadedFile
{
    Storage::persistentFake(FileUploadConfiguration::disk());

    $extension = pathinfo($originalName, PATHINFO_EXTENSION);
    $filename = Str::random(20).'-meta'.str_replace('/', '_', base64_encode($originalName)).'-.'.$extension;

    Storage::disk(FileUploadConfiguration::disk())->put(
        FileUploadConfiguration::directory().'/'.$filename,
        $contents,
    );

    return TemporaryUploadedFile::createFromLivewire($filename);
}

/**
 * Create the Spatie media-library tables used by SpatieTestModel-backed tests.
 *
 * Idempotent — safe to call from multiple beforeEach hooks. Mirrors the schema
 * Spatie's own migration would create, plus a tiny `spatie_test_models` table
 * for the fixture model.
 */
function createSpatieMediaLibraryTables(): void
{
    if (! Schema::hasTable('media')) {
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->morphs('model');
            $table->uuid()->nullable()->unique();
            $table->string('collection_name');
            $table->string('name');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->string('disk');
            $table->string('conversions_disk')->nullable();
            $table->unsignedBigInteger('size');
            $table->json('manipulations');
            $table->json('custom_properties');
            $table->json('generated_conversions');
            $table->json('responsive_images');
            $table->unsignedInteger('order_column')->nullable()->index();
            $table->nullableTimestamps();
        });
    }

    if (! Schema::hasTable('spatie_test_models')) {
        Schema::create('spatie_test_models', function (Blueprint $table) {
            $table->id();
        });
    }
}
