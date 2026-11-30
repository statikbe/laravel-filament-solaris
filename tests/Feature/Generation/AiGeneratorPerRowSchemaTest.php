<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('seed_categories');
});

/** @return array<int, string> */
function perRowSchemaKeys(AiGenerator $generator): array
{
    $resolver = (fn () => $this->resolvePerRowSchemaResolver())->call($generator);

    return array_keys($resolver(new JsonSchemaTypeFactory));
}

it('returns the custom schema without an envelope', function () {
    $generator = AiGenerator::make()
        ->schema(fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()]);

    expect(perRowSchemaKeys($generator))->toBe(['verdict']);
});

it('returns the model property map without an envelope', function () {
    $generator = AiGenerator::make()->forModel(SeedCategory::class)->only(['name', 'slug']);

    $keys = perRowSchemaKeys($generator);

    expect($keys)->toContain('name', 'slug')
        ->not->toContain('records', 'failed', '_index');
});
