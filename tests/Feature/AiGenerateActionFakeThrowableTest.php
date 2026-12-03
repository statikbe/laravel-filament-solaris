<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\GenerateFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    AiGenerateActionFake::reset();
    Schema::dropIfExists('seed_categories');
});

it('throws a Throwable fakeEach() entry for its batched call, failing only that chunk', function () {
    Event::fake([SolarisResponseFailed::class]);
    AiGenerateAction::fakeEach([
        new RuntimeException('boom'),
        ['records' => [['_index' => 0, 'name' => 'Y', 'slug' => 'y']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'Z', 'slug' => 'z']], 'failed' => []],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('batchedSmallBatch');

    AiGenerateAction::assertCalledTimes(3);
    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['Y', 'Z']);
    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $e): bool => $e->exception->getMessage() === 'boom');
});

it('throws a Throwable fakeEach() entry for its per-row call, failing only that row', function () {
    AiGenerateAction::fakeEach([new RuntimeException('boom'), ['name' => 'B']]);

    Livewire::test(GenerateFormComponent::class)->callAction('onePerCallCreate');

    AiGenerateAction::assertCalledTimes(2);
    expect(SeedCategory::query()->pluck('name')->all())->toBe(['B']);
});

it('throws a Throwable fakeEach() entry for the from-scratch call', function () {
    AiGenerateAction::fakeEach([new RuntimeException('boom')]);

    Livewire::test(GenerateFormComponent::class)
        ->callAction('seedCategoriesCreate')
        ->assertNotified(filament_solaris_trans('notifications.error'));

    AiGenerateAction::assertCalledTimes(1);
    expect(SeedCategory::count())->toBe(0);
});
