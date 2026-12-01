<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Enumerable;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Turns what a handler returned for a row into a CollectedResult. A returned
 * model becomes the subject; anything else becomes a JSON-safe value in which
 * models nested anywhere (arrays, collections, JsonSerializable/Arrayable or
 * plain objects) are reduced to `['type' => morph class, 'id' => key]`. A value
 * that can't be JSON-encoded is stored as null and the error is report()-ed —
 * collecting a result never fails the row.
 */
final class ResultValue
{
    private const MAX_DEPTH = 64;

    public static function fromReturn(int $index, ?string $key, mixed $returned): CollectedResult
    {
        if ($returned instanceof Model) {
            return self::fromModel($index, $key, $returned);
        }

        try {
            $value = self::encode($returned);
        } catch (Throwable $e) {
            report($e);
            $value = null;
        }

        return new CollectedResult($index, $key, $value, null);
    }

    public static function fromModel(int $index, ?string $key, Model $model): CollectedResult
    {
        // An unsaved model (no key) can't be referenced: the result has no subject.
        return new CollectedResult($index, $key, null, self::key($model) === null ? null : $model);
    }

    /**
     * Reduce nested models, then round-trip through JSON so the in-memory value
     * matches what the database stores.
     *
     * @throws JsonException|InvalidArgumentException
     */
    private static function encode(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return json_decode(json_encode(self::reduce($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The depth guard turns a self-referencing value into a catchable exception
     * instead of a fatal stack/memory overflow. An empty plain object ends up as
     * `[]` (JSON values are decoded as associative arrays).
     */
    private static function reduce(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('A collected result value is nested too deeply (more than '.self::MAX_DEPTH.' levels) or references itself.');
        }

        $next = $depth + 1;

        // Model first: it is also Arrayable and JsonSerializable, which would dump its attributes.
        if ($value instanceof Model) {
            return ['type' => $value->getMorphClass(), 'id' => self::key($value)];
        }

        if ($value instanceof UnitEnum) {
            return $value;
        }

        // json_encode() silently turns a closure into "{}" — treat it as unencodable.
        if ($value instanceof Closure) {
            throw new InvalidArgumentException('A collected result value cannot contain a closure.');
        }

        if ($value instanceof Enumerable) {
            return self::reduce($value->all(), $next);
        }

        if ($value instanceof JsonSerializable) {
            return self::reduce(self::unwrapped($value, $value->jsonSerialize()), $next);
        }

        if ($value instanceof Arrayable) {
            return self::reduce(self::unwrapped($value, $value->toArray()), $next);
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => self::reduce($item, $next), $value);
        }

        // A plain DateTime has no public properties; Carbon is JsonSerializable (handled above).
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_object($value)) {
            return self::reduce(get_object_vars($value), $next);
        }

        return $value;
    }

    private static function unwrapped(object $object, mixed $serialized): mixed
    {
        if ($serialized === $object) {
            throw new InvalidArgumentException('A collected result value serializes to itself.');
        }

        return $serialized;
    }

    private static function key(Model $model): ?string
    {
        $key = $model->getKey();

        return $key === null ? null : (string) $key;
    }
}
