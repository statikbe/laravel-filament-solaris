<?php

namespace Statikbe\FilamentSolaris\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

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
     *
     * @throws InvalidArgumentException naming the first other value by its key path and type
     */
    public static function assert(array $values, string $subject): void
    {
        self::assertAt($values, $subject, '');
    }

    /** @param  array<array-key, mixed>  $values */
    private static function assertAt(array $values, string $subject, string $path): void
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                self::assertAt($value, $subject, $path.$key.'.');
            } elseif ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException(
                    "{$subject} takes plain values only; {$path}{$key} is a ".get_debug_type($value).'.'
                    .($value instanceof Model ? ' Pass its key.' : ''),
                );
            }
        }
    }
}
