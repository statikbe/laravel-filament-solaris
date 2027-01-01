<?php

namespace Statikbe\FilamentSolaris\Factories;

use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
use Statikbe\FilamentSolaris\Factories\Concerns\FillsItems;
use Statikbe\FilamentSolaris\Factories\Concerns\UpdatesItems;
use Statikbe\FilamentSolaris\Support\TargetFactories;
use Statikbe\FilamentSolaris\Support\WriteResult;
use Throwable;
use UnexpectedValueException;

/**
 * A list of items, each with the fields of the repeater (spec 66). Every field
 * goes through its own factory, so a select in an item keeps to its options; a
 * repeater in an item is this factory again.
 *
 * The form value is a plain list of items, by field path, without item keys:
 * those are given when it is written, to the form as it is then. When the AI
 * changes the items that are there, it is as {@see UpdatesItems} says.
 */
class RepeaterFactory extends ComponentFactory
{
    use FillsItems;
    use UpdatesItems;

    private const SUMMARY_FIELDS = 3;

    private const SUMMARY_LENGTH = 100;

    private ?TargetFactories $targets = null;

    private string $path = '';

    /** The repeater this one is an item field of. */
    private ?self $parent = null;

    /** @var array<string, ComponentFactory>|null */
    private ?array $itemFactories = null;

    /** @internal */
    public function configure(TargetFactories $targets, string $path): static
    {
        $this->targets = $targets;
        $this->path = $path;
        $this->itemFactories = null;
        $this->startingPoint = $targets->startingPoint($path);

        return $this;
    }

    public function responseSchema(JsonSchemaTypeFactory $schema): Type
    {
        if ($this->write()->updates()) {
            return $this->changesSchema($schema, $this->startingPoint()['state'] ?? []);
        }

        $types = array_map(fn (ComponentFactory $factory): Type => $factory->responseSchema($schema), $this->itemFactories());
        $room = $this->room();

        $list = $schema->array()
            ->items($this->repeater()->isSimple() ? Arr::first($types) : $schema->object($types))
            ->required();

        if ($room !== null && $room > 0) {
            $list->max($room);
        }

        $description = $this->buildDescription('');

        return $description === '' ? $list : $list->description($description);
    }

    /**
     * A value that can't be converted is reported and left out, its item keeps
     * the others. An item without any is dropped.
     *
     * @return array<array-key, mixed>
     */
    public function toFormValue(mixed $aiValue): array
    {
        return $this->write()->updates()
            ? $this->toChanges($aiValue, $this->startingPoint()['state'] ?? [])
            : $this->toNewItems($aiValue);
    }

    /** @return list<array<string, mixed>> */
    private function toNewItems(mixed $aiValue): array
    {
        $items = array_map($this->toItem(...), array_values($this->answeredItems($aiValue)));

        return array_values(array_filter($items, fn (array $item): bool => array_filter($item, filled(...)) !== []));
    }

    /** @return array<array-key, mixed> */
    private function answeredItems(mixed $aiValue): array
    {
        return is_array($aiValue)
            ? $aiValue
            : throw new UnexpectedValueException('expected a list of items, got '.get_debug_type($aiValue));
    }

    public function changesNothing(mixed $formValue): bool
    {
        return $formValue === [];
    }

    public function mapValues(mixed $formValue, string $path, Closure $change): mixed
    {
        $formValue = is_array($formValue) ? $formValue : [];

        return $this->write()->updates()
            ? $this->mapChanges($formValue, $path, $change)
            : $this->mapItems($formValue, $path, $change);
    }

    /**
     * @param  array<array-key, mixed>  $items  new ones
     * @param  Closure(string $path, mixed $value): mixed  $change
     * @return array<array-key, mixed>
     */
    private function mapItems(array $items, string $path, Closure $change): array
    {
        $factories = $this->itemFactories();

        return array_map(function (mixed $item) use ($factories, $path, $change): mixed {
            foreach (is_array($item) ? $item : [] as $field => $value) {
                $factory = $factories[$field] ?? null;

                if ($factory !== null) {
                    $item[$field] = $this->nested($factory)?->mapItems($value, "{$path}.{$field}", $change)
                        ?? $factory->mapValues($value, "{$path}.{$field}", $change);
                }
            }

            return $item;
        }, $items);
    }

    public function writeState(mixed $formValue, Closure $set): WriteResult
    {
        $formValue = is_array($formValue) ? $formValue : [];

        return $this->write()->updates()
            ? $this->writeChanges($formValue)
            : $this->addNewItems(array_values($formValue));
    }

    /**
     * @param  list<mixed>  $items
     * @param  array<array-key, mixed>|null  $kept  the items that stay, by key; default: all but the blank ones
     */
    private function addNewItems(array $items, ?array $kept = null): WriteResult
    {
        $repeater = $this->repeater();
        $kept = $kept === null ? $this->keptItems() : array_intersect_key($repeater->getRawState() ?? [], $kept);

        // Nothing to add is no reason to empty the list. A list in a new item only loses its blank one.
        if ($items === [] && $this->replacesItems()) {
            return new WriteResult;
        }

        if (! $this->allowsAdding($repeater)) {
            return new WriteResult(didNotFit: count($items));
        }

        $max = $repeater->getMaxItems();
        $fitting = array_slice($items, 0, $max === null ? null : max(0, $max - count($kept)));

        foreach ($this->addItems($repeater, $kept, count($fitting)) as $position => $key) {
            $this->writeItem($key, $fitting[$position]);
        }

        $repeater->callAfterStateUpdated();

        // Nested lists not counted.
        return new WriteResult(added: count($fitting), didNotFit: count($items) - count($fitting));
    }

    public function prepare(string $label, bool $hasPreview): ?string
    {
        $problem = $this->problem();

        if ($problem !== null) {
            return filament_solaris_trans("notifications.{$problem}", ['field' => "'{$label}'"]);
        }

        $this->ensureFillable();

        if (! $this->replacesItems()) {
            return null;
        }

        // The user has to see what goes: the records are deleted on save.
        if ($this->repeater()->hasRelationship() && ! $hasPreview) {
            throw new RuntimeException("Replacing the items of [{$this->name()}] deletes their records when the form is saved. Add ->withPreview(), so the user sees which.");
        }

        return $this->repeater()->isDeletable()
            ? null
            : filament_solaris_trans('notifications.items_locked', ['field' => "'{$label}'"]);
    }

    /** Items that stay as they are aren't overwritten. */
    public function overwrites(): bool
    {
        return $this->write() !== RepeaterWrite::Append;
    }

    /** Why there is nothing the AI can do now, as the key of a notification. */
    private function problem(): ?string
    {
        $updates = $this->write()->updates();

        return match (true) {
            $updates && $this->repeater()->isDisabled() => 'items_disabled',
            $updates && $this->keptItems() !== [] => null,
            ! $this->write()->adds() => 'items_none',
            default => $this->hasRoom() ? null : 'items_full',
        };
    }

    /** Whether the AI can add anything: false when it is full, disabled or not addable. */
    private function hasRoom(): bool
    {
        return $this->allowsAdding($this->repeater()) && $this->room() !== 0;
    }

    /**
     * Fail on a setting that can't work before the AI is called, in which every
     * exception counts as a failed call.
     *
     * @throws RuntimeException|InvalidArgumentException
     */
    private function ensureFillable(): void
    {
        $fields = $this->fieldsOf($this->itemTemplate($this->repeater()));

        foreach ($this->targets?->pathsIn($this->path) ?? [] as $setting) {
            $isField = Arr::first(array_keys($fields), fn (string $field): bool => $setting === $field || ($fields[$field] instanceof Repeater && str_starts_with($setting, "{$field}.")));

            if ($isField === null) {
                throw $this->cannotFill($setting, 'not a field of its items');
            }
        }

        // The preview doesn't list what goes from a list in an item that stays.
        if ($this->parent?->write()->updates() && $this->replacesItems()) {
            throw new InvalidArgumentException("targetItems('{$this->path}'): the items of a list can't be replaced in items that are updated.");
        }

        foreach ($this->itemFactories() as $factory) {
            $nested = $this->nested($factory);

            if ($nested !== null) {
                $nested->ensureFillable();
            } else {
                $factory->responseSchema(new JsonSchemaTypeFactory);
            }
        }
    }

    private function replacesItems(): bool
    {
        return $this->write() === RepeaterWrite::Replace;
    }

    /** A list in an item that is updated is too, unless it has a setting of its own. In a new item there is nothing to update. */
    private function write(): RepeaterWrite
    {
        $own = $this->targets?->itemWrite($this->path);

        if ($this->parent === null) {
            return $own ?? RepeaterWrite::Append;
        }

        if ($this->parent->write()->updates()) {
            return $own ?? $this->parent->write();
        }

        return $own === null || $own->updates() ? RepeaterWrite::Append : $own;
    }

    /** The factory of a list in the items, null for any other: a list is shown, read and written item by item. */
    private function nested(?ComponentFactory $factory): ?self
    {
        return $factory instanceof self ? $factory : null;
    }

    public function getComponent(): Repeater
    {
        return $this->repeater();
    }

    /**
     * The items with the labels of their fields; without item keys and record ids.
     * Every field the user sees in an item, also one the AI can't fill.
     *
     * @return list<array<string, mixed>>
     */
    public function toPromptContext(mixed $formValue): array
    {
        $items = is_array($formValue) ? $formValue : [];
        $live = $this->repeater()->getItems();
        $context = [];

        foreach ($items as $key => $item) {
            $schema = $live[$key] ?? $this->itemTemplate($this->repeater());
            $context[] = $this->contextOf($schema, is_array($item) ? $item : []);
        }

        return $context;
    }

    public function toSourceContext(mixed $state): mixed
    {
        return $this->toPromptContext($state);
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<string, mixed>
     */
    private function contextOf(Schema $item, array $state): array
    {
        $context = [];

        foreach ($this->fieldsOf($item) as $field => $component) {
            $value = $this->isForThePrompt($component) ? $this->contextOfField($component, $field, $this->stateIn($state, $field)) : null;

            if ($value !== null) {
                $context[$this->keyFor($component, $field, $context)] = $value;
            }
        }

        return $context;
    }

    /**
     * The label of a field, with its name when another one has the same label.
     *
     * @param  array<string, mixed>  $context
     */
    private function keyFor(Field $component, string $field, array $context): string
    {
        $label = $this->labelOf($component, $field);

        return array_key_exists($label, $context) ? "{$label} ({$field})" : $label;
    }

    /** Null for nothing to show. */
    private function contextOfField(Field $component, string $field, mixed $value): mixed
    {
        if (blank($value)) {
            return null;
        }

        $factory = $this->factoryFor($component, $field);

        return match (true) {
            $factory !== null => $factory->toPromptContext($value) ?? $value,
            $this->isFlat($component, $value) => $value,
            default => null,
        };
    }

    /**
     * Whether a raw state can go to the AI without a factory to read it. One with
     * a structure may hold fields the user doesn't see, as a builder's does.
     */
    private function isFlat(Field $field, mixed $value): bool
    {
        return ! is_array($value)
            || $field instanceof KeyValue
            || (array_is_list($value) && array_filter($value, is_scalar(...)) === $value);
    }

    /** What the user doesn't see isn't for the AI either. */
    private function isForThePrompt(Field $field): bool
    {
        return ! $field instanceof Hidden
            && ! $field instanceof BaseFileUpload
            && ! ($field instanceof TextInput && $field->isPassword())
            && ! $this->isHiddenInItem($field);
    }

    /** What the write will change: the new and changed items, and what happens to the others. */
    public function toPreviewDisplay(mixed $formValue): array
    {
        $preview = $this->previewOf($formValue);
        $kept = $this->keptItems();
        $gone = $this->replacesItems() ? $this->itemsWithoutBlanks($this->repeater()) : [];

        /** @var view-string $viewName */
        $viewName = 'filament-solaris::components.preview-items';

        return [
            'display' => view($viewName, [
                ...$preview,
                'kept' => count($kept) - count($preview['changes']),
                'updates' => $this->write()->updates(),
                'gone' => array_values(array_map($this->summaryOf(...), $gone)),
                'deletesRecords' => $gone !== [] && $this->repeater()->hasRelationship(),
            ])->render(),
            'type' => 'html',
        ];
    }

    /**
     * @return array{labels: array<string, string>, rows: list<list<mixed>>, changes: list<array<string, mixed>>}
     */
    private function previewOf(mixed $formValue): array
    {
        return $this->write()->updates()
            ? [...$this->previewTable($formValue['added'] ?? []), 'changes' => $this->previewChanges($formValue['changed'] ?? [])]
            : [...$this->previewTable($formValue), 'changes' => []];
    }

    /**
     * @return array{labels: array<string, string>, rows: list<list<mixed>>} a nested list is a table in its cell
     */
    private function previewTable(mixed $items): array
    {
        $factories = $this->itemFactories();
        $labels = [];

        foreach ($factories as $field => $factory) {
            $labels[$field] = $this->labelOf($factory->getComponent(), $field);
        }

        return [
            'labels' => $labels,
            'rows' => array_values(array_map(fn (mixed $item): array => array_map(
                fn (ComponentFactory $factory, string $field): string|array => $this->nested($factory)?->previewTable($item[$field] ?? [])
                    ?? $this->textOf($factory, $item[$field] ?? null),
                $factories,
                array_keys($factories),
            ), is_array($items) ? $items : [])),
        ];
    }

    /** A value as text, also when its own preview is HTML. */
    private function textOf(ComponentFactory $factory, mixed $value): string
    {
        if (blank($value)) {
            return '';
        }

        $display = $factory->toPreviewDisplay($value);

        return trim($display['type'] === 'html'
            ? html_entity_decode(strip_tags(str_replace('<', ' <', $display['display'])))
            : $display['display']);
    }

    /** An existing item in a line, from its first filled fields. */
    private function summaryOf(mixed $item): string
    {
        $texts = [];

        foreach ($this->itemFactories() as $field => $factory) {
            if ($this->nested($factory) === null && count($texts) < self::SUMMARY_FIELDS) {
                $texts[] = $this->textOf($factory, data_get($item, $field));
            }
        }

        return Str::limit(implode(' · ', array_filter($texts, filled(...))), self::SUMMARY_LENGTH);
    }

    /** @return array<string, mixed> */
    private function toItem(mixed $aiItem): array
    {
        $factories = $this->itemFactories();

        if ($this->repeater()->isSimple()) {
            // In a list with changes it is an object, next to its number.
            $aiItem = [array_key_first($factories) => $this->write()->updates() ? data_get($aiItem, self::SIMPLE_VALUE) : $aiItem];
        }

        $item = [];

        foreach ($factories as $field => $factory) {
            $value = is_array($aiItem) ? $aiItem[$field] ?? null : null;
            $nested = $this->nested($factory);

            // Left out by the AI: the field keeps its default, but a list is empty
            // then. Its default is a blank item, which would be saved as one.
            if ($value === null) {
                if ($nested !== null) {
                    $item[$field] = [];
                }

                continue;
            }

            try {
                $item[$field] = $nested === null ? $factory->toFormValue($value) : $nested->toNewItems($value);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $item;
    }

    /** @param  array<string, mixed>  $values */
    private function writeItem(string|int $key, array $values): void
    {
        $item = $this->repeater()->getChildSchema($key);

        if ($item === null) {
            return;
        }

        $components = array_intersect_key($this->fieldsOf($item), $values, $this->itemFactories());

        // An update also fills fields a blank item can't have: only if this one can, by itself or by its other values.
        $now = $this->write()->updates() ? array_filter($components, $this->canChange(...), ARRAY_FILTER_USE_BOTH) : $components;
        $this->writeFields($now, $values);
        $this->writeFields(array_filter(array_diff_key($components, $now), $this->canChange(...), ARRAY_FILTER_USE_BOTH), $values);
    }

    /**
     * @param  array<string, Field>  $components
     * @param  array<string, mixed>  $values
     */
    private function writeFields(array $components, array $values): void
    {
        foreach ($components as $field => $component) {
            // Made again: this one is for the field of this item, not of the template.
            $factory = $this->factoryFor($component, $field);
            $nested = $this->nested($factory);

            if ($nested !== null) {
                $nested->addNewItems(array_values($values[$field]));
            } else {
                $factory?->writeState($values[$field], $this->setterOf($component));
            }
        }
    }

    /** As form state: fill() would run formatStateUsing() on it. */
    private function setterOf(Field $component): Closure
    {
        return function (mixed $state) use ($component): void {
            $component->state($state);
        };
    }

    /**
     * The raw state of the items that stay.
     *
     * @return array<array-key, mixed>
     */
    private function keptItems(): array
    {
        return $this->replacesItems() ? [] : $this->itemsWithoutBlanks($this->repeater());
    }

    /** How many items can be added; null for any number. */
    private function room(): ?int
    {
        $max = $this->repeater()->getMaxItems();

        return $max === null ? null : max(0, $max - count($this->keptItems()));
    }

    /**
     * The factories of the item fields the AI fills, by their path in the item.
     *
     * @return array<string, ComponentFactory>
     *
     * @throws RuntimeException when a field of `targetItemFields()` can't be filled, or none can
     */
    private function itemFactories(): array
    {
        if ($this->itemFactories !== null) {
            return $this->itemFactories;
        }

        $chosen = $this->targets?->itemFields($this->path);
        $fields = $this->write()->updates()
            ? $this->fieldsOfAnyItem()
            : $this->fieldsOf($this->itemTemplate($this->repeater()));
        $factories = [];

        foreach ($chosen ?? array_keys($fields) as $field) {
            if (! isset($fields[$field])) {
                throw $this->cannotFill($field, 'not a field of its items');
            }

            $component = $fields[$field];
            $isCustom = $this->targets?->isCustom($this->pathTo($field)) ?? false;
            $problem = $isCustom ? null : $this->whyNotFilled($component);
            $factory = $problem === null ? $this->factoryFor($component, $field) : null;

            if ($factory !== null) {
                $factories[$field] = $factory;
            } elseif ($chosen !== null) {
                throw $this->cannotFill($field, $problem ?? 'no factory for '.$component::class.'; use targetSchema() or targetFactory()');
            }
        }

        return $this->itemFactories = $factories !== []
            ? $factories
            : throw new RuntimeException("The AI can't fill any field of repeater [{$this->name()}].");
    }

    private function cannotFill(string $field, string $problem): RuntimeException
    {
        return new RuntimeException("The AI can't fill [{$field}] of repeater [{$this->name()}]: {$problem}.");
    }

    private function factoryFor(Field $component, string $field): ?ComponentFactory
    {
        $factory = ($this->targets ?? new TargetFactories)->make($component, $this->pathTo($field));
        $nested = $this->nested($factory);

        if ($nested !== null) {
            $nested->parent = $this;
        }

        return $factory;
    }

    private function pathTo(string $field): string
    {
        return $this->path === '' ? $field : "{$this->path}.{$field}";
    }

    private function labelOf(Component $component, string $field): string
    {
        $label = $component instanceof Field ? $component->getLabel() : null;

        return match (true) {
            $label instanceof Htmlable => trim(strip_tags($label->toHtml())),
            filled($label) => (string) $label,
            default => Str::headline($field),
        };
    }

    private function name(): string
    {
        return $this->path !== '' ? $this->path : $this->repeater()->getName();
    }

    private function repeater(): Repeater
    {
        return $this->component instanceof Repeater
            ? $this->component
            : throw new RuntimeException(static::class.' is for a '.Repeater::class.', got '.$this->component::class.'.');
    }
}
