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

            return self::get($property, 'required') === true ? $type : self::allowNull($type->required()->nullable());
        }, $properties);
    }

    /**
     * The properties with the optional ones required and nullable themselves, so
     * {@see clean()} leaves their nulls: for a call where null is an answer, not
     * the lack of one. Only these, not what they contain.
     *
     * @param  array<string, Type>  $properties
     * @return array<string, Type>
     */
    public static function expectAll(array $properties): array
    {
        return array_map(
            fn (Type $property): Type => self::get($property, 'required') === true ? $property : (clone $property)->required()->nullable(),
            $properties,
        );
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

    /** The type, not required. {@see Type::required()} can't undo it on every Laravel. */
    public static function optional(Type $type): Type
    {
        $type = clone $type;
        self::set($type, 'required', null);

        return $type;
    }

    /** The type, or null. */
    public static function orNull(Type $type): Type
    {
        return self::allowNull((clone $type)->nullable());
    }

    /**
     * The only values the type allows, or those in its list; null for any.
     *
     * @return array<int, mixed>|null
     */
    public static function allowedValues(Type $type): ?array
    {
        return self::get($type, 'enum') ?? ($type instanceof ArrayType && self::get($type, 'items') !== null
            ? self::get(self::get($type, 'items'), 'enum')
            : null);
    }

    /**
     * The type with more {@see allowedValues()}, if it has a list of them.
     *
     * @param  array<int, mixed>  $values
     */
    public static function alsoAllow(Type $type, array $values): Type
    {
        $allowed = self::allowedValues($type);

        if ($allowed === null || $values === []) {
            return $type;
        }

        $type = clone $type;
        $allowed = array_values(array_unique([...$allowed, ...$values], SORT_REGULAR));

        if (self::get($type, 'enum') !== null) {
            return $type->enum($allowed);
        }

        self::set($type, 'items', (clone self::get($type, 'items'))->enum($allowed));

        return $type;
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

        return self::get($type, 'nullable') === true ? self::allowNull($type) : $type;
    }

    /**
     * Anthropic refuses a list of values for something that can be null, so null
     * stands beside it. Laravel 12 can't say that: there the description has the
     * values, and the AI isn't held to them.
     */
    private static function allowNull(Type $type): Type
    {
        $values = self::get($type, 'enum');

        if ($values === null) {
            return $type;
        }

        $values = array_values(array_filter($values, fn (mixed $value): bool => $value !== null));
        $description = self::get($type, 'description');

        if (! class_exists(AnyOfType::class)) {
            self::set($type, 'enum', null);

            return $type->description(trim("{$description} One of: ".implode(', ', $values).'.'));
        }

        $only = (clone $type)->enum($values);
        self::set($only, 'nullable', null);
        self::set($only, 'description', null);

        $either = (new AnyOfType([$only]))->nullable();
        self::set($either, 'required', self::get($type, 'required'));
        self::set($either, 'description', $description);

        return $either;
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
