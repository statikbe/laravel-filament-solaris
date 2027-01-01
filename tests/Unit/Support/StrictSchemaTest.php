<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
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
        'either' => $s->anyOf([$s->object(['p' => $s->string()]), $s->string()])->required(),
    ];
}

it('makes every property required, at every level, and optional ones nullable', function () {
    $loose = looseSchema();
    $before = (new ObjectType($loose))->toArray();
    $strict = (new ObjectType(StrictSchema::convert($loose)))->toArray();

    expect($strict['required'])->toBe(['name', 'note', 'kind', 'due', 'size', 'rows', 'either'])
        ->and($strict['properties']['name'])->toBe(['type' => 'string'])
        ->and($strict['properties']['note'])->toBe(['description' => 'Free text', 'type' => ['string', 'null']])
        ->and($strict['properties']['kind']['enum'])->toBe(['a', 'b', null])
        ->and($strict['properties']['size']['type'])->toBe(['object', 'null'])
        ->and($strict['properties']['size']['required'])->toBe(['w', 'h'])
        ->and($strict['properties']['rows']['items']['required'])->toBe(['x', 'y'])
        ->and($strict['properties']['rows']['maxItems'])->toBe(3)
        ->and($strict['properties']['either']['anyOf'][0]['required'])->toBe(['p'])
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
        'either' => ['p' => null],
        '_extra' => null,
    ], looseSchema()))->toBe([
        'name' => null,
        'kind' => 'a',
        'due' => null,
        'size' => ['w' => 1],
        'rows' => [['y' => null], ['x' => 'x', 'y' => 'y'], 'odd'],
        'either' => ['p' => null],
        '_extra' => null,
    ]);
});

it('leaves an answer that does not follow the schema alone', function () {
    expect(StrictSchema::clean(['size' => 'big', 'rows' => null], looseSchema()))->toBe(['size' => 'big', 'rows' => null])
        ->and(StrictSchema::clean([], looseSchema()))->toBe([]);
});
