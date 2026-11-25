<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GeneratedRows;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\SourceRows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->integer('weight');
        $table->boolean('is_active');
        $table->string('status');
        $table->integer('priority');
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
});

it('materialises a Builder source eagerly', function () {
    foreach (['a', 'b'] as $name) {
        SeedCategory::query()->create(['name' => $name, 'weight' => 1, 'is_active' => true, 'status' => 'draft', 'priority' => 1]);
    }

    $rows = Rows::from(SeedCategory::query());

    expect($rows)->toBeInstanceOf(SourceRows::class)
        ->and($rows->getSource())->toBeInstanceOf(Collection::class)
        ->and($rows->getSource())->toHaveCount(2);
});

it('keeps a plain iterable source as given', function () {
    expect(Rows::from([['id' => 1]])->getSource())->toBe([['id' => 1]]);
});

it('defaults perCall to 10 and keeps context and userInput', function () {
    $rows = Rows::from([]);

    expect($rows->getPerCall())->toBe(10)
        ->and($rows->getContext())->toBe([])
        ->and($rows->getUserInput())->toBe([]);

    $rows->perCall(25)->context(['name'])->userInput(['tone' => 'warm']);

    expect($rows->getPerCall())->toBe(25)
        ->and($rows->getContext())->toBe(['name'])
        ->and($rows->getUserInput())->toBe(['tone' => 'warm']);
});

it('has no perCall or context on generated rows', fn () => expect(method_exists(GeneratedRows::class, 'perCall'))->toBeFalse()
    ->and(method_exists(GeneratedRows::class, 'context'))->toBeFalse());

it('carries the count and userInput on generated rows', function () {
    $rows = Rows::generate(5)->userInput(['topic' => 'x']);

    expect($rows)->toBeInstanceOf(GeneratedRows::class)
        ->and($rows->getCount())->toBe(5)
        ->and($rows->getUserInput())->toBe(['topic' => 'x']);
});

it('rejects a generate count below 1', function () {
    Rows::generate(0);
})->throws(InvalidArgumentException::class);

it('builds Create and Update destinations', function () {
    expect(Create::records())->toBeInstanceOf(Create::class)
        ->and(Update::records())->toBeInstanceOf(Update::class);
});

it('defaults Inline to untracked with the failure report on', function () {
    $inline = Inline::make();

    expect($inline->isTracked())->toBeFalse()
        ->and($inline->getCompletionHandlers())->toBe([])
        ->and($inline->attachesFailureReport())->toBeTrue();

    $inline->track()->onCompletion(['A', 'B'])->failureReport(false);

    expect($inline->isTracked())->toBeTrue()
        ->and($inline->getCompletionHandlers())->toBe(['A', 'B'])
        ->and($inline->attachesFailureReport())->toBeFalse();

    expect($inline->track(false)->isTracked())->toBeFalse();
});

it('carries Queued completion handlers and failure report', function () {
    $queued = Queued::make();

    expect($queued->getCompletionHandlers())->toBe([])
        ->and($queued->attachesFailureReport())->toBeTrue()
        ->and(method_exists(Queued::class, 'isTracked'))->toBeFalse();

    $queued->onCompletion(['A'])->failureReport(false);

    expect($queued->getCompletionHandlers())->toBe(['A'])
        ->and($queued->attachesFailureReport())->toBeFalse();
});

it('rejects a perCall below 1', function () {
    Rows::from([])->perCall(0);
})->throws(InvalidArgumentException::class, 'AiGenerator: Rows::from()->perCall() needs at least 1.');
