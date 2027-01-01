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
use Livewire\Component as LivewireComponent;
use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\WritesFieldState;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
use Statikbe\FilamentSolaris\Factories\Concerns\FillsItems;
use Statikbe\FilamentSolaris\Support\TargetFactories;
use Throwable;
use UnexpectedValueException;

/**
 * A list of items, each with the fields of the repeater (spec 66). Every field
 * goes through its own factory, so a select in an item keeps to its options; a
 * repeater in an item is this factory again.
 *
 * The form value is a plain list of items, by field path, without item keys:
 * those are given when it is written, to the form as it is then.
 */
class RepeaterFactory extends ComponentFactory implements WritesFieldState
{
    use FillsItems;

    private const SUMMARY_FIELDS = 3;

    private const SUMMARY_LENGTH = 100;

    private ?TargetFactories $targets = null;

    private string $path = '';

    /** @var array<string, ComponentFactory>|null */
    private ?array $itemFactories = null;

    private int $itemsThatDidNotFit = 0;

    /** What the action set for the fields of the items, and where this repeater is among its targets. */
    public function configure(TargetFactories $targets, string $path): static
    {
        $this->targets = $targets;
        $this->path = $path;
        $this->itemFactories = null;

        return $this;
    }

    public function responseSchema(JsonSchemaTypeFactory $schema): Type
    {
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
     * @return list<array<string, mixed>>
     */
    public function toFormValue(mixed $aiValue): array
    {
        if (! is_array($aiValue)) {
            throw new UnexpectedValueException('expected a list of items, got '.get_debug_type($aiValue));
        }

        $items = array_map($this->toItem(...), array_values($aiValue));

        return array_values(array_filter($items, fn (array $item): bool => array_filter($item, filled(...)) !== []));
    }

    /**
     * The items with each value as `$change` returns it, for the sanitizers.
     *
     * @param  Closure(string $path, mixed $value, ComponentFactory $factory): mixed  $change  path as in `words.text`
     * @return array<array-key, mixed>
     */
    public function mapValues(mixed $items, Closure $change): array
    {
        $factories = $this->itemFactories();

        return array_map(function (mixed $item) use ($factories, $change): mixed {
            foreach (is_array($item) ? $item : [] as $field => $value) {
                $factory = $factories[$field] ?? null;

                if ($factory !== null) {
                    $item[$field] = $factory instanceof self
                        ? $factory->mapValues($value, $change)
                        : $change($this->pathTo($field), $value, $factory);
                }
            }

            return $item;
        }, is_array($items) ? $items : []);
    }

    public function writeState(mixed $formValue, LivewireComponent $livewire): void
    {
        $repeater = $this->repeater();
        $items = array_values(is_array($formValue) ? $formValue : []);
        $kept = $this->keptItems();

        // Nothing to add is no reason to empty the list. A list in a new item only loses its blank one.
        if ($items === [] && $this->replacesItems()) {
            return;
        }

        if (! $this->allowsAdding($repeater)) {
            $this->itemsThatDidNotFit = count($items);

            return;
        }

        $max = $repeater->getMaxItems();
        $fitting = array_slice($items, 0, $max === null ? null : max(0, $max - count($kept)));
        $this->itemsThatDidNotFit = count($items) - count($fitting);

        foreach ($this->addItems($repeater, $kept, count($fitting)) as $position => $key) {
            $this->writeItem($key, $fitting[$position], $livewire);
        }

        $repeater->callAfterStateUpdated();
    }

    /** How many items the last {@see writeState()} left out because the list was full, nested lists not counted. */
    public function itemsThatDidNotFit(): int
    {
        return $this->itemsThatDidNotFit;
    }

    /** Whether the AI can add anything: false when it is full, disabled or not addable. */
    public function hasRoom(): bool
    {
        return $this->allowsAdding($this->repeater()) && $this->room() !== 0;
    }

    /**
     * Fail on a setting that can't work before the AI is called, in which every
     * exception counts as a failed call.
     *
     * @throws RuntimeException|InvalidArgumentException
     */
    public function ensureFillable(): void
    {
        $fields = $this->fieldsOf($this->itemTemplate($this->repeater()));

        foreach ($this->targets?->pathsIn($this->path) ?? [] as $setting) {
            $isField = Arr::first(array_keys($fields), fn (string $field): bool => $setting === $field || ($fields[$field] instanceof Repeater && str_starts_with($setting, "{$field}.")));

            if ($isField === null) {
                throw $this->cannotFill($setting, 'not a field of its items');
            }
        }

        foreach ($this->itemFactories() as $factory) {
            $factory instanceof self ? $factory->ensureFillable() : $factory->responseSchema(new JsonSchemaTypeFactory);
        }
    }

    public function replacesItems(): bool
    {
        return $this->targets?->itemWrite($this->path) === RepeaterWrite::Replace;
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
            $value = $state[$field] ?? data_get($state, $field);

            if (blank($value) || ! $this->isForThePrompt($component)) {
                continue;
            }

            $factory = $this->factoryFor($component, $field);

            if ($factory === null && ! $this->isFlat($component, $value)) {
                continue;
            }

            $context[$this->labelOf($component, $field)] = $factory?->toPromptContext($value) ?? $value;
        }

        return $context;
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

    /** What the write will change: the new items, and what happens to the ones that are there. */
    public function toPreviewDisplay(mixed $formValue): array
    {
        $kept = $this->keptItems();
        $gone = $this->replacesItems() ? $this->itemsWithoutBlanks($this->repeater()) : [];

        /** @var view-string $viewName */
        $viewName = 'filament-solaris::components.preview-items';

        return [
            'display' => view($viewName, [
                ...$this->previewTable($formValue),
                'kept' => count($kept),
                'gone' => array_values(array_map($this->summaryOf(...), $gone)),
                'deletesRecords' => $gone !== [] && $this->repeater()->hasRelationship(),
            ])->render(),
            'type' => 'html',
        ];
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
                fn (ComponentFactory $factory, string $field): string|array => $factory instanceof self
                    ? $factory->previewTable($item[$field] ?? [])
                    : $this->textOf($factory, $item[$field] ?? null),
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
            if (! $factory instanceof self && count($texts) < self::SUMMARY_FIELDS) {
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
            $aiItem = [array_key_first($factories) => $aiItem];
        }

        $item = [];

        foreach ($factories as $field => $factory) {
            $value = is_array($aiItem) ? $aiItem[$field] ?? null : null;

            // Left out by the AI: the field keeps its default, but a list is empty
            // then. Its default is a blank item, which would be saved as one.
            if ($value === null) {
                if ($factory instanceof self) {
                    $item[$field] = [];
                }

                continue;
            }

            try {
                $item[$field] = $factory->toFormValue($value);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $item;
    }

    /** @param  array<string, mixed>  $values */
    private function writeItem(string|int $key, array $values, LivewireComponent $livewire): void
    {
        $item = $this->repeater()->getChildSchema($key);

        if ($item === null) {
            return;
        }

        $allowed = $this->itemFactories();

        foreach ($this->fieldsOf($item) as $field => $component) {
            if (! array_key_exists($field, $values) || ! isset($allowed[$field])) {
                continue;
            }

            // Made again: this one is for the field of this item, not of the template.
            $factory = $this->factoryFor($component, $field);

            if ($factory instanceof WritesFieldState) {
                $factory->writeState($values[$field], $livewire);
            } else {
                // As form state: fill() would run formatStateUsing() on it.
                $component->state($values[$field]);
            }
        }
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
        $fields = $this->fieldsOf($this->itemTemplate($this->repeater()));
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
        return ($this->targets ?? new TargetFactories)->make($component, $this->pathTo($field));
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
