<?php

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Exceptions;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\ResultValue;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\UuidSubject;

it('keeps scalars and arrays as the value', function (mixed $returned) {
    $result = ResultValue::fromReturn(3, 'k', $returned);

    expect($result)->toBeInstanceOf(CollectedResult::class)
        ->and($result->index)->toBe(3)
        ->and($result->key)->toBe('k')
        ->and($result->value)->toBe($returned)
        ->and($result->subject)->toBeNull();
})->with([
    'string' => ['hello'],
    'int' => [42],
    'bool' => [true],
    'null' => [null],
    'list' => [[1, 2, 3]],
    'map' => [['score' => 7, 'tags' => ['a', 'b']]],
]);

it('turns a returned model into the subject with an empty value', function () {
    $model = (new SeedCategory)->forceFill(['id' => 5, 'name' => 'secret']);
    $result = ResultValue::fromReturn(0, null, $model);

    expect($result->subject)->toBe($model)
        ->and($result->value)->toBeNull()
        ->and($result->key)->toBeNull();
});

it('builds a subject-only result from a model', function () {
    $model = (new UuidSubject)->forceFill(['id' => '9b2f1c3e-0000-4000-8000-000000000001']);
    $result = ResultValue::fromModel(2, 'x', $model);

    expect($result->index)->toBe(2)
        ->and($result->key)->toBe('x')
        ->and($result->subject)->toBe($model)
        ->and($result->value)->toBeNull();
});

it('reduces nested models to morph references, never attribute dumps', function () {
    $int = (new SeedCategory)->forceFill(['id' => 5, 'name' => 'secret']);
    $uuid = (new UuidSubject)->forceFill(['id' => '9b2f1c3e-0000-4000-8000-000000000001', 'name' => 'secret']);

    $result = ResultValue::fromReturn(0, null, ['main' => $int, 'others' => [$uuid], 'list' => collect([$int])]);

    expect($result->subject)->toBeNull()
        ->and($result->value)->toBe([
            'main' => ['type' => $int->getMorphClass(), 'id' => '5'],
            'others' => [['type' => $uuid->getMorphClass(), 'id' => '9b2f1c3e-0000-4000-8000-000000000001']],
            'list' => [['type' => $int->getMorphClass(), 'id' => '5']],
        ]);
});

it('stores null and reports when the value cannot be encoded', function (Closure $make, string $reported) {
    Exceptions::fake();

    $result = ResultValue::fromReturn(1, 'k', $make());

    expect($result->value)->toBeNull()
        ->and($result->index)->toBe(1)
        ->and($result->key)->toBe('k')
        ->and($result->subject)->toBeNull();
    Exceptions::assertReported($reported);
})->with([
    'closure' => [fn () => fn () => 'x', InvalidArgumentException::class],
    'nested closure' => [fn () => ['a' => fn () => 'x'], InvalidArgumentException::class],
    'resource' => [fn () => fopen('php://memory', 'r'), JsonException::class],
    'invalid utf8' => [fn () => "\xB1\x31", JsonException::class],
]);

it('reduces models nested inside any object to morph references', function (Closure $wrap) {
    $model = (new SeedCategory)->forceFill(['id' => 5, 'name' => 'secret']);

    $result = ResultValue::fromReturn(0, null, $wrap($model));

    expect($result->value)->toBe(['item' => ['type' => $model->getMorphClass(), 'id' => '5']])
        ->and(json_encode($result->value))->not->toContain('secret');
})->with([
    'JsonSerializable' => [fn (Model $m) => new class($m) implements JsonSerializable
    {
        public function __construct(private Model $m) {}

        public function jsonSerialize(): array
        {
            return ['item' => $this->m];
        }
    }],
    'Arrayable' => [fn (Model $m) => new class($m) implements Arrayable
    {
        public function __construct(private Model $m) {}

        public function toArray(): array
        {
            return ['item' => $this->m];
        }
    }],
    'stdClass' => [fn (Model $m) => (object) ['item' => $m]],
]);

it('stores null and reports a value that references itself', function (Closure $make) {
    Exceptions::fake();

    $result = ResultValue::fromReturn(4, 'k', $make());

    expect($result->value)->toBeNull()
        ->and($result->index)->toBe(4)
        ->and($result->key)->toBe('k')
        ->and($result->subject)->toBeNull();
    Exceptions::assertReported(InvalidArgumentException::class);
})->with([
    'self-referencing stdClass' => [function () {
        $a = new stdClass;
        $a->self = $a;

        return $a;
    }],
    'jsonSerialize returning $this' => [fn () => new class implements JsonSerializable
    {
        public function jsonSerialize(): mixed
        {
            return $this;
        }
    }],
    'toArray returning $this' => [fn () => new class implements Arrayable
    {
        public function toArray(): mixed
        {
            return $this;
        }
    }],
    'object with two self-references' => [function () {
        $o = new stdClass;
        $o->a = $o;
        $o->b = $o;

        return $o;
    }],
    'array referencing itself twice' => [function () {
        $a = [];
        $a['x'] = &$a;
        $a['y'] = &$a;

        return $a;
    }],
    'too many values' => [fn () => array_fill(0, 10_001, 1)],
]);

it('encodes a wide value under the node budget and a shared (non-cyclic) object', function () {
    $shared = (object) ['n' => 1];
    $wide = array_fill(0, 4_000, ['ok' => true]);

    expect(ResultValue::fromReturn(0, null, $wide)->value)->toBe($wide)
        ->and(ResultValue::fromReturn(0, null, ['a' => $shared, 'b' => $shared])->value)
        ->toBe(['a' => ['n' => 1], 'b' => ['n' => 1]]);
});

it('formats a plain DateTime as an ATOM string', function () {
    $date = new DateTimeImmutable('2026-12-01 10:30:00', new DateTimeZone('UTC'));

    expect(ResultValue::fromReturn(0, null, ['at' => $date])->value)->toBe(['at' => '2026-12-01T10:30:00+00:00']);
});

it('stores an empty plain object as an empty array', function () {
    expect(ResultValue::fromReturn(0, null, new stdClass)->value)->toBe([]);
});

it('casts stringables to strings', function () {
    expect(ResultValue::fromReturn(0, null, ['s' => str('hi'), 'list' => [1]])->value)
        ->toBe(['s' => 'hi', 'list' => [1]]);
});

it('drops the subject of an unsaved model and nests it with a null id', function () {
    $unsaved = new SeedCategory(['name' => 'secret']);

    expect(ResultValue::fromModel(0, null, $unsaved)->subject)->toBeNull()
        ->and(ResultValue::fromReturn(0, null, $unsaved)->subject)->toBeNull()
        ->and(ResultValue::fromReturn(0, null, ['m' => $unsaved])->value)
        ->toBe(['m' => ['type' => $unsaved->getMorphClass(), 'id' => null]]);
});

it('round-trips falsy, unicode and float values without turning them into null', function (mixed $value) {
    expect(ResultValue::fromReturn(0, null, $value)->value)->toBe($value);
})->with([
    'false' => [false],
    'zero' => [0],
    'empty string' => [''],
    'empty array' => [[]],
    'zero float' => [0.0],
    'float' => [3.14],
    'unicode' => ['héllo — 日本語 🚀'],
]);
