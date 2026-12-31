<?php

namespace Statikbe\FilamentSolaris\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Generation\Create;

/**
 * Checks values an app hands over to be stored with a run: they have to come
 * back the same from the queue and the database, so only plain ones will do.
 * One difference is left: a float without decimals, such as `1.0`, comes back as
 * `1` from JSON.
 *
 * @internal
 */
final class PlainValues
{
    /**
     * Strings, integers, floats, booleans, null and arrays of these pass.
     *
     * @param  array<array-key, mixed>  $values
     * @param  string  $subject  the setter that got the values, as the message starts with it
     * @param  array<int, class-string>  $alsoAllow  the enum and date types that pass too, for values stored serialized only ({@see Create::fixedAttributes()})
     *
     * @throws InvalidArgumentException naming the first other value by its key path and type
     */
    public static function assert(array $values, string $subject, array $alsoAllow = []): void
    {
        self::assertAt($values, $subject, '', $alsoAllow);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<int, class-string>  $alsoAllow
     */
    private static function assertAt(array $values, string $subject, string $path, array $alsoAllow): void
    {
        $allowed = $alsoAllow === [] ? 'plain values' : 'plain values, enums and dates';

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                self::assertAt($value, $subject, $path.$key.'.', $alsoAllow);
            } elseif ($value !== null && ! is_scalar($value) && ! self::isOneOf($value, $alsoAllow)) {
                throw new InvalidArgumentException(
                    "{$subject} takes {$allowed} only; {$path}{$key} is a ".get_debug_type($value).'.'
                    .($value instanceof Model ? ' Pass its key.' : ''),
                );
            }
        }
    }

    /** @param  array<int, class-string>  $types */
    private static function isOneOf(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            if ($value instanceof $type) {
                return true;
            }
        }

        return false;
    }
}
