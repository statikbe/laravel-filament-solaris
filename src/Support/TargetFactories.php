<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Concerns\HasTargetFields;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
use Statikbe\FilamentSolaris\Factories\ComponentFactory;
use Statikbe\FilamentSolaris\Factories\RepeaterFactory;
use Statikbe\FilamentSolaris\Factories\SchemaFactory;

/**
 * Makes the factory of a target field with what the action set for it
 * ({@see HasTargetFields}). By path, so the fields of a repeater's items get
 * theirs the same way: `words`, `words.kind`, `words.examples.sentence`.
 *
 * @internal
 */
final readonly class TargetFactories
{
    /**
     * @param  array<string, Closure>  $scopes
     * @param  array<string, string>  $hints
     * @param  array<string, bool>  $fuzzyEnabled
     * @param  array<string, float>  $fuzzyThresholds
     * @param  array<string, array{0: Closure, 1: ?Closure}>  $schemas  the schema, and the conversion to form state
     * @param  array<string, class-string<ComponentFactory>|Closure>  $factories
     * @param  array<string, array<int, string>>  $itemFields
     * @param  array<string, RepeaterWrite>  $itemWrites
     * @param  array<string, array{prompt: string, state: array<array-key, mixed>}>  $startingPoints  of an earlier turn of the chat
     * @param  (Closure(): bool)|null  $isStrict
     */
    public function __construct(
        private array $scopes = [],
        private array $hints = [],
        private array $fuzzyEnabled = [],
        private array $fuzzyThresholds = [],
        private array $schemas = [],
        private array $factories = [],
        private array $itemFields = [],
        private array $itemWrites = [],
        private array $startingPoints = [],
        private ?Closure $isStrict = null,
    ) {}

    /** Null when the component has no factory and the action gave none. */
    public function make(Component $component, string $path): ?ComponentFactory
    {
        $factory = $this->create($component, $path);

        if ($factory === null) {
            return null;
        }

        // The one check on a class here: as one value it would replace the items, and with them their records on save.
        if ($component instanceof Repeater && $this->isCustom($path) && ! $factory instanceof RepeaterFactory) {
            throw new InvalidArgumentException("[{$path}] is a repeater: use targetSchema() or targetFactory() on a field of its items, such as '{$path}.name'. Only a subclass of ".RepeaterFactory::class.' can fill the repeater itself.');
        }

        if (isset($this->hints[$path])) {
            $factory->hint($this->hints[$path]);
        }

        return $factory->configure($this, $path);
    }

    public function fuzzyMatching(string $path): ?bool
    {
        return $this->fuzzyEnabled[$path] ?? null;
    }

    public function fuzzyThreshold(string $path): ?float
    {
        return $this->fuzzyThresholds[$path] ?? null;
    }

    /** Whether the action itself says how the AI fills this field. */
    public function isCustom(string $path): bool
    {
        return isset($this->schemas[$path]) || isset($this->factories[$path]);
    }

    /** @return array<int, string> the settings made for something in the items of this path, relative to the item */
    public function pathsIn(string $path): array
    {
        $paths = array_keys([
            ...$this->scopes, ...$this->hints, ...$this->fuzzyEnabled, ...$this->fuzzyThresholds,
            ...$this->schemas, ...$this->factories, ...$this->itemFields, ...$this->itemWrites,
        ]);

        return array_values(array_map(
            fn (string $inner): string => Str::after($inner, "{$path}."),
            array_filter($paths, fn (string $inner): bool => str_starts_with($inner, "{$path}.")),
        ));
    }

    /** @return array<int, string>|null the item fields to fill, relative to the item; null for every one that can be */
    public function itemFields(string $path): ?array
    {
        return $this->itemFields[$path] ?? null;
    }

    /** Null when the action didn't set it. */
    public function itemWrite(string $path): ?RepeaterWrite
    {
        return $this->itemWrites[$path] ?? null;
    }

    /** @return array{prompt: string, state: array<array-key, mixed>}|null */
    public function startingPoint(string $path): ?array
    {
        return $this->startingPoints[$path] ?? null;
    }

    /** Whether the AI has to answer every field (spec 73). */
    public function isStrict(): bool
    {
        return $this->isStrict !== null && ($this->isStrict)();
    }

    private function create(Component $component, string $path): ?ComponentFactory
    {
        $scope = $this->scopes[$path] ?? null;

        if (isset($this->schemas[$path])) {
            return new SchemaFactory($component, $this->schemas[$path][0], $this->schemas[$path][1]);
        }

        $factory = $this->factories[$path] ?? app(ComponentFactoryResolver::class)->resolveFactoryClassForComponent($component);

        if (! $factory instanceof Closure) {
            return $factory === null ? null : $factory::make($component, $scope);
        }

        $instance = $factory($component);

        return $instance instanceof ComponentFactory
            ? $instance
            : throw new InvalidArgumentException("targetFactory('{$path}'): the closure must return a ".ComponentFactory::class.', got '.get_debug_type($instance).'.');
    }
}
