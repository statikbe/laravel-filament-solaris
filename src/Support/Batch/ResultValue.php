<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Enumerable;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Turns what a handler returned for a row into a CollectedResult. A returned
 * model becomes the subject; anything else becomes a JSON-safe value in which
 * nested models are reduced to `['type' => morph class, 'id' => key]`. A value
 * that can't be JSON-encoded is stored as null and the error is report()-ed —
 * collecting a result never fails the row.
 */
final class ResultValue
{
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
        return new CollectedResult($index, $key, null, $model);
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

        return json_decode(json_encode(self::reduce($value), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function reduce(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return ['type' => $value->getMorphClass(), 'id' => (string) $value->getKey()];
        }

        if ($value instanceof Enumerable) {
            $value = $value->all();
        }

        if (is_array($value)) {
            return array_map(self::reduce(...), $value);
        }

        // json_encode() silently turns a closure into "{}" — treat it as unencodable.
        if ($value instanceof Closure) {
            throw new InvalidArgumentException('A collected result value cannot contain a closure.');
        }

        return $value;
    }
}
