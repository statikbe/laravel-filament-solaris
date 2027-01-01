<?php

namespace Statikbe\FilamentSolaris\Factories\Concerns;

use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

/**
 * Reading and writing the items of a repeater (spec 66), on Filament's own
 * terms. Apart from the factory because a builder's items need the same.
 */
trait FillsItems
{
    /** @var array{0: mixed}|null the state of a new item, without the keys of items in it */
    private ?array $blankItem = null;

    /** A key no item has: the place of the template among the items. */
    private const TEMPLATE_KEY = 'solaris-template';

    /**
     * A new, empty item to read the fields from. Built as Filament builds one for
     * an item: the template itself is one shared object that Filament changes
     * while it makes the items, so on it `$get()` may read an existing item, and
     * it has the parent's model.
     */
    protected function itemTemplate(Repeater $repeater): Schema
    {
        /** @var Schema $template */
        $template = $repeater->getChildSchema();

        return $template->getClone()
            ->statePath(self::TEMPLATE_KEY)
            ->constantState([])
            ->constantStateFromRawState()
            ->model($repeater->hasRelationship() ? $repeater->getRelatedModel() : null);
    }

    /**
     * The fields of an item through its layout components, by their path in the
     * item. Not those inside a field: a nested repeater is one field here.
     *
     * @return array<string, Field>
     */
    protected function fieldsOf(Schema $item): array
    {
        $prefix = $item->getStatePath().'.';
        $fields = [];

        $walk = function (Schema $schema) use (&$walk, &$fields, $prefix): void {
            foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
                if ($component instanceof Field) {
                    $fields[Str::after((string) $component->getStatePath(), $prefix)] = $component;

                    continue;
                }

                foreach ($component->getChildSchemas(withHidden: true) as $child) {
                    $walk($child);
                }
            }
        };

        $walk($item);

        return $fields;
    }

    /** Hidden itself or in a hidden section: Filament's isHidden() doesn't look around the field. */
    protected function isHiddenInItem(Field $field): bool
    {
        for ($component = $field; $component !== null; $component = $component->getContainer()->getParentComponent()) {
            if ($component instanceof Repeater && $component !== $field) {
                return false;
            }

            if ($component->isHidden()) {
                return true;
            }
        }

        return false;
    }

    /** Whether items can be added at all, however many there are. */
    protected function allowsAdding(Repeater $repeater): bool
    {
        return $repeater->getClone()->maxItems(null)->isAddable();
    }

    /** Why the AI can't fill this item field, or null when it can. */
    protected function whyNotFilled(Field $field): ?string
    {
        return match (true) {
            $field instanceof BaseFileUpload => 'a file field',
            $this->isHiddenInItem($field) => 'hidden on a new item',
            $field->isDisabled() => 'disabled',
            // A relationship field isn't dehydrated either: it saves itself.
            ! $field->isDehydrated() && ! (method_exists($field, 'getRelationshipName') && filled($field->getRelationshipName())) => 'not saved (dehydrated(false))',
            default => null,
        };
    }

    /**
     * Add items after the kept ones: first all keys at once, then each item's
     * defaults, as Filament's own "add" does. Returns the keys.
     *
     * @param  array<array-key, mixed>  $kept  raw state of the items that stay
     * @return array<int, string|int>
     */
    protected function addItems(Repeater $repeater, array $kept, int $count): array
    {
        $state = $kept;
        $keys = [];

        for ($i = 0; $i < $count; $i++) {
            $key = $repeater->generateUuid();

            if ($key !== null && array_key_exists($key, $state)) {
                // Of the app's own making, from the items there are: show it the new ones.
                $repeater->rawState($state);
                $key = $repeater->generateUuid();
            }

            if ($key === null || array_key_exists($key, $state)) {
                $state[] = [];
                $key = array_key_last($state);
            } else {
                $state[$key] = [];
            }

            $keys[] = $key;
        }

        $repeater->rawState($state);

        foreach ($keys as $key) {
            $repeater->getChildSchema($key)?->fill();
        }

        return $keys;
    }

    /**
     * The items without the blank ones nobody touched, such as the one
     * `defaultItems(1)` adds: equal to an item that is added now. Never a record.
     *
     * @return array<array-key, mixed>
     */
    protected function itemsWithoutBlanks(Repeater $repeater): array
    {
        $state = $repeater->getRawState() ?? [];
        $candidates = $repeater->hasRelationship()
            ? array_diff_key($state, $repeater->getCachedExistingRecords()->all())
            : $state;

        if ($candidates === []) {
            return $state;
        }

        // Once per factory: filling an item runs the app's default() closures and hooks.
        if ($this->blankItem === null) {
            [$key] = $this->addItems($repeater, $state, 1);
            $this->blankItem = [$this->withoutItemKeys($repeater->getRawState()[$key])];
            $repeater->rawState($state);
        }

        [$blank] = $this->blankItem;

        return array_diff_key($state, array_filter($candidates, fn (mixed $item): bool => $this->withoutItemKeys($item) === $blank));
    }

    /** The random keys of nested items differ between two blank ones. */
    private function withoutItemKeys(mixed $state): mixed
    {
        if (! is_array($state)) {
            return $state;
        }

        $state = array_map($this->withoutItemKeys(...), $state);

        return $state !== [] && array_filter(array_keys($state), Str::isUuid(...)) === array_keys($state) ? array_values($state) : $state;
    }
}
