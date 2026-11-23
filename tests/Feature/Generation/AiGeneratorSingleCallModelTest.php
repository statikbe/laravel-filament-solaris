<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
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

/**
 * Run the callback with prompt logging on and return the schema logged with the prompt.
 *
 * @return array<string, mixed>
 */
function loggedSingleCallSchema(Closure $run): array
{
    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);

    $messages = [];
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->withArgs(function (string $m, array $c) use (&$messages) {
        $messages[$m] = $c;

        return true;
    });

    $run();

    return $messages['Filament Solaris — Prompt']['schema'];
}

it('builds the single-call schema from forModel()', function () {
    SolarisAgent::fake([['name' => 'n']]);

    $schema = loggedSingleCallSchema(fn () => AiGenerator::make()->prompt('P')->forModel(SeedCategory::class)->runInline());

    expect(array_keys($schema))->toEqualCanonicalizing(['name', 'slug', 'description', 'weight', 'is_active', 'status', 'priority']);
});

it('honours only(), except(), columnHints() and columnEnums() on a single call', function () {
    SolarisAgent::fake([['name' => 'n']]);

    $schema = loggedSingleCallSchema(fn () => AiGenerator::make()->prompt('P')
        ->forModel(SeedCategory::class)
        ->only(['name', 'slug', 'weight'])
        ->except(['weight'])
        ->columnHints(['name' => 'A catchy name'])
        ->columnEnums(['slug' => ['a', 'b']])
        ->runInline());

    expect(array_keys($schema))->toEqualCanonicalizing(['name', 'slug'])
        ->and(json_encode($schema['name']))->toContain('A catchy name')
        ->and(json_encode($schema['slug']))->toContain('"a"');
});

it('throws when forModel() and schema() are both set on a single call', function () {
    SolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => AiGenerator::make()->prompt('P')
        ->forModel(SeedCategory::class)
        ->schema(fn ($s) => ['t' => $s->string()])
        ->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->forModel() and ->schema() both define the response schema; use one.');

    SolarisAgent::assertNeverPrompted();
});

it('keeps the batch path unchanged when forModel() and schema() are both set', function () {
    SolarisAgent::fake([['records' => [['_index' => 0, 'name' => 'A', 'weight' => 1, 'is_active' => true, 'status' => 'draft', 'priority' => 1]], 'failed' => []]]);

    $summary = AiGenerator::make()->prompt('P')
        ->forModel(SeedCategory::class)
        ->schema(fn ($s) => ['t' => $s->string()])
        ->createRecords()
        ->count(1)
        ->runInline();

    // Pinned: the batch path ignores ->schema() and never throws the single-call both-schemas error.
    expect($summary)->not->toBeNull()
        ->and(SeedCategory::count())->toBe(1);
});

it('combines conversational() with forModel()', function () {
    ConversationalSolarisAgent::fake([['_message' => 'm', 'name' => 'N', 'slug' => 's']]);

    config()->set('filament-solaris.prompt_logging.enabled', true);
    config()->set('filament-solaris.prompt_logging.channel', null);

    $messages = [];
    Log::shouldReceive('channel')->with(null)->andReturnSelf();
    Log::shouldReceive('debug')->withArgs(function (string $m, array $c) use (&$messages) {
        $messages[$m] = $c;

        return true;
    });

    $result = AiGenerator::make()->prompt('P')
        ->forModel(SeedCategory::class)
        ->only(['name', 'slug'])
        ->conversational()
        ->runInline();

    expect($result->data)->toMatchArray(['name' => 'N', 'slug' => 's'])
        ->and(array_keys($messages['Filament Solaris — Prompt']['schema']))->toEqualCanonicalizing(['name', 'slug'])
        ->and(array_keys($messages['Filament Solaris — Agent Schema']['schema']))->toContain('name', 'slug', '_message');
});
