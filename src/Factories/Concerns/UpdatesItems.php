<?php

namespace Statikbe\FilamentSolaris\Factories\Concerns;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
use Statikbe\FilamentSolaris\Factories\ComponentFactory;
use Statikbe\FilamentSolaris\Factories\RepeaterFactory;
use Statikbe\FilamentSolaris\Support\StrictSchema;
use Statikbe\FilamentSolaris\Support\WriteResult;
use Throwable;
use UnexpectedValueException;

/**
 * Changing the items a repeater has (spec 74), for {@see RepeaterFactory}.
 *
 * The AI gets them numbered and answers with the changed ones. The form value is
 * then `['changed' => [item key => [field => ['from' => …, 'to' => …]]], 'added'
 * => [item, …]]`. A nested repeater has such a value of its own instead of from
 * and to, or a list of new items when it only adds.
 */
trait UpdatesItems
{
    /** Not a name a field is likely to have. */
    private const NUMBER = '_number';

    private const READ_ONLY = '_read_only';

    private const OPTIONS = '_options';

    /** What the AI calls the field of a simple repeater, which has no name to the user. */
    private const SIMPLE_VALUE = 'value';

    /** @var array<string, array<int, mixed>> */
    private array $usualValues = [];

    /** @var array{prompt: string, state: list<array{key: string|int, values: array<string, mixed>, allowed: array<string, array<int, mixed>>}>}|null */
    private ?array $startingPoint = null;

    public function startingPoint(): ?array
    {
        if (! $this->write()->updates()) {
            return null;
        }

        if ($this->startingPoint === null) {
            [$state, $listing] = $this->readExisting();
            $json = json_encode($listing, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

            $this->startingPoint = [
                'prompt' => "## Existing items of `{$this->name()}`\n\n{$json}\n\n{$this->rulesForChanges()}"
                    .' `'.self::OPTIONS.'` has the options of a field in that item, when it has others.'
                    .' In a follow-up, give all your changes again: each answer replaces the earlier one.',
                'state' => $state,
            ];
        }

        return $this->startingPoint;
    }

    private function rulesForChanges(): string
    {
        $number = self::NUMBER;

        return implode(' ', [
            "Return only the items you change, each with its `{$number}`.",
            $this->targets?->isStrict()
                ? 'Give every field of such an item: repeat the value of a field you don\'t change, null empties a field.'
                : 'Give only the fields you change: a field you leave out keeps its value, null empties it.',
            '`'.self::READ_ONLY.'` is there for context, you can\'t change it.',
            ...$this->rulesForAdding(),
        ]);
    }

    /** @return list<string> a rule for this list, and for each list in its items */
    private function rulesForAdding(): array
    {
        $rules = [match ($this->write()) {
            RepeaterWrite::Update => "You can't add items to `{$this->name()}`.",
            RepeaterWrite::UpdateAndAppend => "You can add items to `{$this->name()}`: those have no `".self::NUMBER.'`.',
            default => "You can only add items to `{$this->name()}`: give the new ones, without the ones that are there.",
        }];

        foreach ($this->itemFactories() as $factory) {
            $rules = [...$rules, ...($this->nested($factory)?->rulesForAdding() ?? [])];
        }

        return $rules;
    }

    /** @param  list<array{key: string|int, values: array<string, mixed>, allowed: array<string, array<int, mixed>>}>  $existing */
    private function changesSchema(JsonSchemaTypeFactory $schema, array $existing): Type
    {
        $strict = $this->targets?->isStrict() ?? false;
        $adds = $this->write()->adds();

        $number = $schema->integer()->description($adds
            ? 'The number of the existing item to change. None for a new item.'
            : 'The number of the existing item to change.');

        $types = [self::NUMBER => $adds ? $number : $number->required()];

        foreach ($this->itemFactories() as $field => $factory) {
            $nested = $this->nested($factory);

            // A copy: a custom schema may hand out the same type every time.
            $type = clone ($nested?->write()->updates()
                ? $nested->changesSchema($schema, array_merge(...array_filter(array_column(array_column($existing, 'values'), $field))))
                : $factory->responseSchema($schema));

            // What an item has or can have, though a new one can't.
            $type = StrictSchema::alsoAllow($type, array_merge(...array_column(array_column($existing, 'allowed'), $field)));

            if (! $strict) {
                $type = StrictSchema::optional($type);
            }

            $types[$this->answerKey($field)] = $this->canBeEmptied($factory) ? StrictSchema::orNull($type) : $type;
        }

        return $schema->array()
            ->items($schema->object($types)->required())
            ->description($this->buildDescription($this->rulesForChanges()))
            ->required();
    }

    /** A list isn't emptied: that would delete its items. */
    private function canBeEmptied(ComponentFactory $factory): bool
    {
        $component = $factory->getComponent();

        return $this->nested($factory) === null && ! ($component instanceof Field && $component->isRequired());
    }

    private function answerKey(string $field): string
    {
        return $this->repeater()->isSimple() ? self::SIMPLE_VALUE : $field;
    }

    /**
     * The items as they are now: with their keys and the state of the fields the
     * AI can change, and as the AI sees them. Without untouched blank ones.
     *
     * @return array{0: list<array{key: string|int, values: array<string, mixed>, allowed: array<string, array<int, mixed>>}>, 1: list<array<string, mixed>>}
     */
    private function readExisting(): array
    {
        $state = [];
        $listing = [];

        foreach ($this->itemsWithoutBlanks($this->repeater()) as $key => $item) {
            $schema = $this->repeater()->getChildSchema($key);

            if ($schema === null) {
                continue;
            }

            [$values, $shown, $allowed] = $this->readItem($schema, is_array($item) ? $item : []);
            $state[] = ['key' => $key, 'values' => $values, 'allowed' => $allowed];
            $listing[] = [self::NUMBER => count($state), ...$shown];
        }

        return [$state, $listing];
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, array<int, mixed>>}
     */
    private function readItem(Schema $schema, array $item): array
    {
        $values = [];
        $shown = [];
        $readOnly = [];
        $options = [];
        $allowed = [];

        foreach ($this->fieldsOf($schema) as $field => $component) {
            if (! $this->isForThePrompt($component)) {
                continue;
            }

            $value = $this->stateIn($item, $field);
            $canChange = $this->canChange($component, $field);
            $nested = $canChange ? $this->nested($this->itemFactories()[$field]) : null;

            if ($nested?->write()->updates()) {
                // That of this item, not of the template.
                [$values[$field], $shown[$this->answerKey($field)]] = $this->nested($this->factoryInItem($component, $field))?->readExisting() ?? [[], []];

                continue;
            }

            if ($canChange) {
                $values[$field] = $nested === null ? $value : null;
            }

            if ($canChange && $nested === null) {
                $factory = $this->factoryInItem($component, $field);
                $shown[$this->answerKey($field)] = $current = $factory->toAiValue($value);

                $type = $factory->responseSchema(new JsonSchemaTypeFactory);
                $own = StrictSchema::allowedValues($type);

                if ($own !== null) {
                    $usual = $this->usualValues($field);
                    $more = array_values(array_diff([...$own, ...$this->listOf($current)], $usual));
                    $allowed += $more === [] ? [] : [$field => $more];

                    if ($own !== $usual) {
                        $options[$this->answerKey($field)] = $type->toArray()['description'] ?? $own;
                    }
                }
            } elseif (($context = $this->contextOfField($component, $field, $value)) !== null) {
                $readOnly[$this->keyFor($component, $field, $readOnly)] = $context;
            }
        }

        return [$values, [...$shown, ...array_filter([self::OPTIONS => $options, self::READ_ONLY => $readOnly])], $allowed];
    }

    /**
     * The values the schema allows for a field without looking at the items.
     *
     * @return array<int, mixed>
     */
    private function usualValues(string $field): array
    {
        return $this->usualValues[$field] ??= StrictSchema::allowedValues($this->itemFactories()[$field]->responseSchema(new JsonSchemaTypeFactory)) ?? [];
    }

    /** @return array<int, mixed> */
    private function listOf(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [$value], filled(...)));
    }

    /**
     * The fields of an item, each of one where it can be filled: a field that is
     * hidden or disabled in a new item may not be in those that are there.
     *
     * @return array<string, Field>
     */
    private function fieldsOfAnyItem(): array
    {
        $fields = $this->fieldsOf($this->itemTemplate($this->repeater()));

        foreach ($this->repeater()->getItems() as $item) {
            foreach ($this->fieldsOf($item) as $field => $component) {
                if (! isset($fields[$field]) || ($this->whyNotFilled($fields[$field]) !== null && $this->whyNotFilled($component) === null)) {
                    $fields[$field] = $component;
                }
            }
        }

        return $fields;
    }

    /** Whether the AI fills this field, and it can be filled in this item as well. */
    private function canChange(Field $component, string $field): bool
    {
        if (! isset($this->itemFactories()[$field])) {
            return false;
        }

        // With a schema or factory of its own, only what this item says counts.
        return $this->targets?->isCustom($this->pathTo($field))
            ? ! $this->isHiddenInItem($component) && ! $component->isDisabled()
            : $this->whyNotFilled($component) === null;
    }

    private function factoryInItem(Field $component, string $field): ComponentFactory
    {
        $factory = $this->itemFactories()[$field];

        // One the app made for a component, or a list, can hold more of it than we know.
        return $this->targets?->isCustom($this->pathTo($field)) || $this->nested($factory) !== null
            ? $this->factoryFor($component, $field) ?? $factory
            : $factory->forItem($component);
    }

    /** @param  array<array-key, mixed>  $item */
    private function stateIn(array $item, string $field): mixed
    {
        return $item[$field] ?? data_get($item, $field);
    }

    /**
     * @param  list<array{key: string|int, values: array<string, mixed>, allowed: array<string, array<int, mixed>>}>  $existing
     * @return array{changed: array<array-key, array<string, mixed>>, added: list<array<string, mixed>>}|array{} empty when nothing changes
     */
    private function toChanges(mixed $aiValue, array $existing): array
    {
        if (! is_array($aiValue)) {
            throw new UnexpectedValueException('expected a list of items, got '.get_debug_type($aiValue));
        }

        $changed = [];
        $new = [];
        $seen = [];

        foreach ($aiValue as $answer) {
            $number = is_array($answer) ? $answer[self::NUMBER] ?? null : null;

            if ($number === null) {
                $new[] = $answer;

                continue;
            }

            $item = is_numeric($number) ? $existing[(int) $number - 1] ?? null : null;

            if ($item === null || isset($seen[(int) $number])) {
                continue;
            }

            $seen[(int) $number] = true;

            // Gone when the user deleted it since the first turn of the chat.
            $schema = $this->repeater()->getChildSchema($item['key']);
            $changes = $schema === null ? [] : $this->changesOf($schema, $answer, $item['values']);

            if ($changes !== []) {
                $changed[$item['key']] = $changes;
            }
        }

        $added = $this->write()->adds() ? $this->toNewItems($new) : [];

        return $changed === [] && $added === [] ? [] : ['changed' => $changed, 'added' => $added];
    }

    /**
     * @param  array<array-key, mixed>  $answer
     * @param  array<string, mixed>  $values  the state the AI got
     * @return array<string, mixed>
     */
    private function changesOf(Schema $item, array $answer, array $values): array
    {
        $changes = [];

        foreach ($this->fieldsOf($item) as $field => $component) {
            $key = $this->answerKey($field);

            if (! array_key_exists($key, $answer) || ! array_key_exists($field, $values) || ! $this->canChange($component, $field)) {
                continue;
            }

            $factory = $this->factoryInItem($component, $field);
            $nested = $this->nested($factory);

            if ($answer[$key] === null && ! $this->canBeEmptied($factory)) {
                continue;
            }

            try {
                if ($nested === null) {
                    $change = $this->changeOf($factory, $values[$field], $answer[$key]);
                } else {
                    $change = $nested->write()->updates() ? $nested->toChanges($answer[$key], $values[$field]) : $nested->toNewItems($answer[$key]);
                }

                if ($change !== []) {
                    $changes[$field] = $change;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $changes;
    }

    /** @return array{from: mixed, to: mixed}|array{} */
    private function changeOf(ComponentFactory $factory, mixed $from, mixed $answer): array
    {
        $current = $factory->toAiValue($from);

        // Before the conversion, which may not know a value of before, as an option that is gone.
        if ($this->isSame($answer, $current)) {
            return [];
        }

        $to = $answer === null ? $this->emptyState($factory) : $factory->toFormValue($answer);
        $allowed = StrictSchema::allowedValues($factory->responseSchema(new JsonSchemaTypeFactory));

        if ($allowed !== null && is_array($to) && is_array($answer) && is_array($from)) {
            // For the same reason: options that are gone stay when the AI repeats them.
            $known = $this->listOf($factory->toAiValue($to));
            $to = [...$to, ...array_filter($from, fn (mixed $value): bool => in_array((string) $value, $answer) && ! in_array((string) $value, $known))];
        } elseif ($allowed !== null && array_diff($this->listOf($factory->toAiValue($to)), $allowed) !== []) {
            // An option of another item.
            return [];
        }

        // Compared as the AI sees them: the same text can have another state.
        return $this->isSame($current, $factory->toAiValue($to)) ? [] : ['from' => $from, 'to' => $to];
    }

    private function emptyState(ComponentFactory $factory): mixed
    {
        try {
            return $factory->toFormValue(null);
        } catch (Throwable) {
            // A conversion of the app's own may not expect null.
            return null;
        }
    }

    /** Whether two states are the same after a trip to the browser, which can change their type and the order of their keys. */
    private function isSame(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            return array_diff_key($a, $b) === [] && array_diff_key($b, $a) === []
                && array_filter(array_keys($a), fn (string|int $key): bool => ! $this->isSame($a[$key], $b[$key])) === [];
        }

        if (blank($a) || blank($b)) {
            return blank($a) && blank($b);
        }

        // As text, so 1 is '1', and true is 1, but '007' isn't '7'.
        $text = fn (mixed $value): mixed => is_scalar($value) ? (string) (is_bool($value) ? (int) $value : $value) : $value;

        return $text($a) === $text($b);
    }

    /** @param  array<string, mixed>  $formValue */
    private function writeChanges(array $formValue): WriteResult
    {
        $repeater = $this->repeater();
        $state = $repeater->getRawState() ?? [];
        $new = $formValue['added'] ?? [];

        // Before the changes: an item they empty isn't a blank one nobody touched.
        $kept = $new === [] ? [] : $this->keptItems();
        $changed = $skipped = $didNotFit = 0;

        foreach ($formValue['changed'] ?? [] as $key => $changes) {
            // Deleted while the preview was open?
            $item = array_key_exists($key, $state) ? $repeater->getChildSchema($key) : null;

            if ($item === null) {
                $skipped++;

                continue;
            }

            $result = $this->changeItem($item, is_array($state[$key]) ? $state[$key] : [], $changes);
            $changed += min(1, (int) $result->changed);
            $skipped += $result->skipped;
            $didNotFit += $result->didNotFit;
        }

        // Not without new items: it drops the blank ones.
        $result = $new === [] ? new WriteResult : $this->addNewItems($new, $kept);

        // Adding calls it itself.
        if ($changed > 0 && ($new === [] || ! $this->allowsAdding($repeater))) {
            $repeater->callAfterStateUpdated();
        }

        return new WriteResult($changed, $result->added, $skipped, $didNotFit + $result->didNotFit);
    }

    /**
     * @param  array<array-key, mixed>  $state  of the item as it is now
     * @param  array<string, mixed>  $changes
     * @return WriteResult with the number of changed fields
     */
    private function changeItem(Schema $item, array $state, array $changes): WriteResult
    {
        // All before the first write: one change can disable the field of another.
        $components = array_filter($this->fieldsOf($item), fn (Field $component, string $field): bool => isset($changes[$field]) && $this->canChange($component, $field), ARRAY_FILTER_USE_BOTH);
        $changed = $skipped = $didNotFit = 0;

        foreach ($changes as $field => $change) {
            $component = $components[$field] ?? null;

            if ($component === null) {
                $skipped++;

                continue;
            }

            $factory = $this->factoryInItem($component, $field);

            if ($this->nested($factory) !== null) {
                $result = $factory->writeState($change, $this->setterOf($component));
                $changed += (int) $result->changed + $result->added;
                $skipped += $result->skipped;
                $didNotFit += $result->didNotFit;
            } elseif ($this->isSame($this->stateIn($state, $field), $change['from'])) {
                $factory->writeState($change['to'], $this->setterOf($component));
                $changed++;
            } else {
                // The user changed it while the preview was open: theirs stays.
                $skipped++;
            }
        }

        return new WriteResult(changed: $changed, skipped: $skipped, didNotFit: $didNotFit);
    }

    /**
     * @param  array<string, mixed>  $formValue
     * @param  Closure(string $path, mixed $value): mixed  $change
     * @return array<string, mixed>
     */
    private function mapChanges(array $formValue, string $path, Closure $change): array
    {
        $factories = $this->itemFactories();

        $changed = [];

        foreach ($formValue['changed'] ?? [] as $key => $changes) {
            foreach ($changes as $field => $value) {
                $factory = $factories[$field];

                if ($this->nested($factory) !== null) {
                    $value = $factory->mapValues($value, "{$path}.{$field}", $change);
                } else {
                    $value['to'] = $factory->mapValues($value['to'], "{$path}.{$field}", $change);

                    // Sanitized back to what it was.
                    $value = $this->isSame($value['from'], $value['to']) ? [] : $value;
                }

                if ($value !== []) {
                    $changed[$key][$field] = $value;
                }
            }
        }

        $added = $this->mapItems($formValue['added'] ?? [], $path, $change);

        return $changed === [] && $added === [] ? [] : ['changed' => $changed, 'added' => $added];
    }

    /**
     * The changed items with the old and the new value of their changed fields.
     *
     * @param  array<array-key, array<string, mixed>>  $changed
     * @return list<array{title: string, fields: list<array<string, mixed>>}>
     */
    private function previewChanges(array $changed): array
    {
        $previews = [];
        $number = 0;

        foreach ($this->repeater()->getRawState() ?? [] as $key => $state) {
            $number++;
            $item = isset($changed[$key]) ? $this->repeater()->getChildSchema($key) : null;

            if ($item === null) {
                continue;
            }

            $components = $this->fieldsOf($item);
            $fields = [];

            foreach ($changed[$key] as $field => $change) {
                $component = $components[$field] ?? null;

                if ($component === null) {
                    continue;
                }

                $factory = $this->factoryInItem($component, $field);
                $label = $this->labelOf($component, $field);

                $fields[] = $this->nested($factory) !== null
                    ? ['label' => $label, 'items' => $this->nested($factory)->previewOf($change)]
                    : ['label' => $label, 'from' => $this->textOf($factory, $change['from']), 'to' => $this->textOf($factory, $change['to'])];
            }

            $previews[] = ['title' => trim("{$number}. {$this->summaryOf($state)}"), 'fields' => $fields];
        }

        return $previews;
    }
}
