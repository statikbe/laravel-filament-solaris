<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;
use Illuminate\JsonSchema\Types\AnyOfType;
use Illuminate\JsonSchema\Types\ArrayType;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;

/**
 * Strict mode (spec 73) accepts required properties only. An optional one is
 * sent as required-but-nullable, and a null that comes back for it is taken out
 * again: the caller sees a property that isn't there, as without strict mode.
 * A property that was required keeps its null.
 */
final class StrictSchema
{
    /**
     * The properties as strict mode accepts them. The given types are not
     * changed: a custom schema may hand out the same ones for every call.
     *
     * @param  array<string, Type>  $properties
     * @return array<string, Type>
     */
    public static function convert(array $properties): array
    {
        return array_map(function (Type $property): Type {
            $type = self::convertType($property);

            if (self::get($property, 'required') !== true) {
                $type->required()->nullable();
                $enum = self::get($type, 'enum');

                // The value has to be in the list as well.
                if ($enum !== null && ! in_array(null, $enum, true)) {
                    $type->enum([...$enum, null]);
                }
            }

            return $type;
        }, $properties);
    }

    /**
     * The answer without the nulls of optional properties.
     *
     * @param  array<array-key, mixed>  $answer
     * @param  array<string, Type>  $properties  as they were before {@see convert()}
     * @return array<array-key, mixed>
     */
    public static function clean(array $answer, array $properties): array
    {
        foreach ($properties as $name => $property) {
            if (! array_key_exists($name, $answer)) {
                continue;
            }

            if ($answer[$name] === null && self::get($property, 'required') !== true) {
                unset($answer[$name]);

                continue;
            }

            $answer[$name] = self::cleanValue($answer[$name], $property);
        }

        return $answer;
    }

    private static function convertType(Type $type): Type
    {
        $type = clone $type;

        match (true) {
            $type instanceof ObjectType => self::set($type, 'properties', self::convert(self::get($type, 'properties'))),
            $type instanceof ArrayType && self::get($type, 'items') !== null => self::set($type, 'items', self::convertType(self::get($type, 'items'))),
            $type instanceof AnyOfType => self::set($type, 'schemas', array_map(self::convertType(...), $type->schemas())),
            default => null,
        };

        return $type;
    }

    /** Not inside an anyOf: the answer doesn't say which of its schemas it follows. */
    private static function cleanValue(mixed $value, Type $type): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if ($type instanceof ObjectType) {
            return self::clean($value, self::get($type, 'properties'));
        }

        $items = $type instanceof ArrayType ? self::get($type, 'items') : null;

        return $items === null ? $value : array_map(fn (mixed $item): mixed => self::cleanValue($item, $items), $value);
    }

    /** The types have setters only. */
    private static function get(Type $type, string $property): mixed
    {
        return Closure::bind(fn (): mixed => $this->{$property}, $type, $type::class)();
    }

    private static function set(Type $type, string $property, mixed $value): void
    {
        Closure::bind(fn () => $this->{$property} = $value, $type, $type::class)();
    }
}
