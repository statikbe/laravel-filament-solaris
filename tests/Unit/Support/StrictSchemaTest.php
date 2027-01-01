<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\AnyOfType;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Statikbe\FilamentSolaris\Support\StrictSchema;

/** @return array<string, Type> */
function looseSchema(): array
{
    $s = new JsonSchemaTypeFactory;

    return [
        'name' => $s->string()->required(),
        'note' => $s->string()->description('Free text'),
        'kind' => $s->string()->enum(['a', 'b']),
        'due' => $s->string()->nullable()->required(),
        'size' => $s->object(['w' => $s->integer()->required(), 'h' => $s->integer()]),
        'rows' => $s->array()->items($s->object(['x' => $s->string(), 'y' => $s->string()->nullable()->required()]))->max(3)->required(),
    ];
}

/** As Anthropic takes it too: it refuses an enum with the type `['string', 'null']`. Laravel 12 has no anyOf. */
function valuesOrNull(array $values): array
{
    return class_exists(AnyOfType::class)
        ? ['anyOf' => [['enum' => $values, 'type' => 'string'], ['type' => 'null']]]
        : ['description' => 'One of: '.implode(', ', $values).'.', 'type' => ['string', 'null']];
}

it('makes every property required, at every level, and optional ones nullable', function () {
    $loose = looseSchema();
    $before = (new ObjectType($loose))->toArray();
    $strict = (new ObjectType(StrictSchema::convert($loose)))->toArray();

    expect($strict['required'])->toBe(['name', 'note', 'kind', 'due', 'size', 'rows'])
        ->and($strict['properties']['name'])->toBe(['type' => 'string'])
        ->and($strict['properties']['note'])->toBe(['description' => 'Free text', 'type' => ['string', 'null']])
        ->and($strict['properties']['kind'])->toBe(valuesOrNull(['a', 'b']))
        ->and($strict['properties']['size']['type'])->toBe(['object', 'null'])
        ->and($strict['properties']['size']['required'])->toBe(['w', 'h'])
        ->and($strict['properties']['rows']['items']['required'])->toBe(['x', 'y'])
        ->and($strict['properties']['rows']['maxItems'])->toBe(3)
        // The given types stay as they were, so converting again gives the same.
        ->and((new ObjectType($loose))->toArray())->toBe($before)
        ->and((new ObjectType(StrictSchema::convert($loose)))->toArray())->toBe($strict);
});

it('takes the nulls of optional properties out of the answer, and only those', function () {
    expect(StrictSchema::clean([
        'name' => null,
        'note' => null,
        'kind' => 'a',
        'due' => null,
        'size' => ['w' => 1, 'h' => null],
        'rows' => [['x' => null, 'y' => null], ['x' => 'x', 'y' => 'y'], 'odd'],
        '_extra' => null,
    ], looseSchema()))->toBe([
        'name' => null,
        'kind' => 'a',
        'due' => null,
        'size' => ['w' => 1],
        'rows' => [['y' => null], ['x' => 'x', 'y' => 'y'], 'odd'],
        '_extra' => null,
    ]);
});

it('leaves an answer that does not follow the schema alone', function () {
    expect(StrictSchema::clean(['size' => 'big', 'rows' => null], looseSchema()))->toBe(['size' => 'big', 'rows' => null])
        ->and(StrictSchema::clean([], looseSchema()))->toBe([]);
});

it('lets every nullable list of values be null, also nested', function () {
    $s = new JsonSchemaTypeFactory;
    $strict = (new ObjectType(StrictSchema::convert([
        'a' => $s->string()->enum(['x'])->nullable()->required(),
        'b' => $s->array()->items($s->string()->enum(['x'])->nullable())->required(),
        'c' => $s->string()->enum(['x'])->required(),
    ])))->toArray()['properties'];

    expect($strict['a'])->toBe(valuesOrNull(['x']))
        ->and($strict['b']['items'])->toBe(valuesOrNull(['x']))
        ->and($strict['c']['enum'])->toBe(['x']);
});

it('keeps the nulls of properties it expects an answer for, not those inside them', function () {
    $s = new JsonSchemaTypeFactory;
    $expected = StrictSchema::expectAll(['note' => $s->string(), 'size' => $s->object(['h' => $s->integer()])]);

    expect(StrictSchema::clean(['note' => null, 'size' => ['h' => null]], $expected))->toBe(['note' => null, 'size' => []]);
});

it('converts the schemas of an anyOf, and leaves the nulls in its answer', function () {
    $s = new JsonSchemaTypeFactory;
    $loose = ['either' => $s->anyOf([$s->object(['p' => $s->string()]), $s->string()])->required()];
    $strict = (new ObjectType(StrictSchema::convert($loose)))->toArray();

    expect($strict['properties']['either']['anyOf'][0]['required'])->toBe(['p'])
        ->and(StrictSchema::clean(['either' => ['p' => null]], $loose))->toBe(['either' => ['p' => null]]);
})->skip(! method_exists(JsonSchemaTypeFactory::class, 'anyOf'), 'Laravel 12 has no anyOf().');
