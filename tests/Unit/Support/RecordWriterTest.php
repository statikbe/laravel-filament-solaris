<?php

use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->integer('weight')->default(0);
        $table->boolean('is_active')->default(true);
        $table->string('status')->default('draft');
        $table->integer('priority')->default(1);
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
});

it('creates a new record on the create terminal', function () {
    (new RecordWriter(SeedCategory::class, RecordWriter::CREATE))->write(['_index' => 0], ['name' => 'Fresh']);

    expect(SeedCategory::query()->where('name', 'Fresh')->exists())->toBeTrue();
});

it('updates the given model on the update terminal', function () {
    $model = SeedCategory::create(['name' => 'Old']);

    (new RecordWriter(SeedCategory::class, RecordWriter::UPDATE))->write($model, ['name' => 'New']);

    expect($model->fresh()->name)->toBe('New');
});

it('runs the SanitizerExecutor over attributes before creating', function () {
    (new RecordWriter(SeedCategory::class, RecordWriter::CREATE, SanitizerExecutor::make(new StripTagsSanitizer)))
        ->write(['_index' => 0], ['name' => 'Hello <script>alert(1)</script>']);

    expect(SeedCategory::query()->value('name'))->toBe('Hello alert(1)');
});

it('sanitizes before updating too', function () {
    $model = SeedCategory::create(['name' => 'Old']);

    (new RecordWriter(SeedCategory::class, RecordWriter::UPDATE, SanitizerExecutor::make(new StripTagsSanitizer)))
        ->write($model, ['name' => '<b>New</b>']);

    expect($model->fresh()->name)->toBe('New');
});

it('re-fetches and updates by pk when the row is a plain descriptor (worker path)', function () {
    $model = SeedCategory::create(['name' => 'Old']);

    (new RecordWriter(SeedCategory::class, RecordWriter::UPDATE))->write(['id' => $model->id], ['name' => 'Patched']);

    expect($model->fresh()->name)->toBe('Patched');
});

it('throws when an update target no longer exists', function () {
    (new RecordWriter(SeedCategory::class, RecordWriter::UPDATE))->write(['id' => 999999], ['name' => 'X']);
})->throws(RuntimeException::class, 'no longer exists');

it('returns the created model', function () {
    $model = (new RecordWriter(SeedCategory::class, RecordWriter::CREATE))->write(['_index' => 0], ['name' => 'Fresh']);

    expect($model)->toBeInstanceOf(SeedCategory::class)
        ->and($model->exists)->toBeTrue()
        ->and($model->name)->toBe('Fresh');
});

it('returns the updated model', function () {
    $live = SeedCategory::create(['name' => 'Old']);

    $returned = (new RecordWriter(SeedCategory::class, RecordWriter::UPDATE))->write($live, ['name' => 'New']);
    $refetched = (new RecordWriter(SeedCategory::class, RecordWriter::UPDATE))->write(['id' => $live->id], ['name' => 'Newer']);

    expect($returned)->toBe($live)
        ->and($returned->name)->toBe('New')
        ->and($refetched)->toBeInstanceOf(SeedCategory::class)
        ->and($refetched->is($live))->toBeTrue()
        ->and($refetched->name)->toBe('Newer');
});

it('writeRow returns a WrittenRecord with identifier, model, input and empty metadata', function () {
    $live = SeedCategory::create(['name' => 'Old']);

    $written = (new RecordWriter(SeedCategory::class, RecordWriter::UPDATE))->writeRow($live->id, $live, ['name' => 'New']);

    expect($written)->toBeInstanceOf(WrittenRecord::class)
        ->and($written->identifier)->toBe($live->id)
        ->and($written->model)->toBe($live)
        ->and($written->model->name)->toBe('New')
        ->and($written->input)->toBe($live)
        ->and($written->metadata)->toBe([]);

    $created = (new RecordWriter(SeedCategory::class, RecordWriter::CREATE))->writeRow(0, null, ['name' => 'Fresh']);

    expect($created->identifier)->toBe(0)
        ->and($created->input)->toBeNull()
        ->and($created->model->name)->toBe('Fresh');
});
