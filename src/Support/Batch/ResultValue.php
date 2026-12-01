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

    private const MAX_NODES = 10_000;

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

        $stack = [];
        $visited = 0;

        return json_decode(
            json_encode(self::reduce($value, 0, $stack, $visited), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Bounded walk: a depth cap, a total node budget and cycle detection on the
     * objects currently being descended into turn self-referencing or runaway
     * values into a catchable exception instead of a fatal or a hung worker.
     * An empty plain object ends up as `[]` (JSON is decoded as associative arrays).
     *
     * @param  array<int, true>  $stack  ids of the objects on the recursion stack
     */
    private static function reduce(mixed $value, int $depth, array &$stack, int &$visited): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('A collected result value is nested too deeply (more than '.self::MAX_DEPTH.' levels).');
        }

        if (++$visited > self::MAX_NODES) {
            throw new InvalidArgumentException('A collected result value is too large (more than '.self::MAX_NODES.' nested values).');
        }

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

        if (is_array($value)) {
            $reduced = [];
            foreach ($value as $itemKey => $item) {
                $reduced[$itemKey] = self::reduce($item, $depth + 1, $stack, $visited);
            }

            return $reduced;
        }

        // A plain DateTime has no public properties; Carbon is JsonSerializable (handled in unwrap()).
        if ($value instanceof DateTimeInterface && ! $value instanceof JsonSerializable) {
            return $value->format(DATE_ATOM);
        }

        if ($value instanceof Stringable && ! $value instanceof JsonSerializable && ! $value instanceof Arrayable) {
            return (string) $value;
        }

        if (! is_object($value)) {
            return $value;
        }

        $id = spl_object_id($value);
        if (isset($stack[$id])) {
            throw new InvalidArgumentException('A collected result value references itself.');
        }

        $stack[$id] = true;

        try {
            return self::reduce(self::unwrap($value), $depth + 1, $stack, $visited);
        } finally {
            unset($stack[$id]);
        }
    }

    private static function unwrap(object $value): mixed
    {
        return match (true) {
            $value instanceof Enumerable => $value->all(),
            $value instanceof JsonSerializable => $value->jsonSerialize(),
            $value instanceof Arrayable => $value->toArray(),
            default => get_object_vars($value),
        };
    }

    private static function key(Model $model): ?string
    {
        $key = $model->getKey();

        return $key === null ? null : (string) $key;
    }
}
