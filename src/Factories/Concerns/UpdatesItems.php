<?php

namespace Statikbe\FilamentSolaris\Factories\Concerns;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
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

    /** What the AI calls the field of a simple repeater, which has no name to the user. */
    private const SIMPLE_VALUE = 'value';

    /** @var array{prompt: string, state: list<array{key: string|int, values: array<string, mixed>}>}|null */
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
                'prompt' => "## Existing items of `{$this->name()}`\n\n{$json}\n\n{$this->rulesForChanges()}",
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

    private function changesSchema(JsonSchemaTypeFactory $schema): Type
    {
        $strict = $this->targets?->isStrict() ?? false;
        $adds = $this->write()->adds();

        $number = $schema->integer()->description($adds
            ? 'The number of the existing item to change. None for a new item.'
            : 'The number of the existing item to change.');

        $types = [self::NUMBER => $adds ? $number : $number->required()];

        foreach ($this->itemFactories() as $field => $factory) {
            // A copy: a custom schema may hand out the same type every time.
            $type = clone $factory->responseSchema($schema);

            if (! $strict) {
                $type = StrictSchema::optional($type);
            }

            $types[$this->answerKey($field)] = $this->canBeEmptied($field) ? StrictSchema::orNull($type) : $type;
        }

        return $schema->array()
            ->items($schema->object($types)->required())
            ->description($this->buildDescription($this->rulesForChanges()))
            ->required();
    }

    /** A list isn't emptied: that would delete its items. */
    private function canBeEmptied(string $field): bool
    {
        $factory = $this->itemFactories()[$field];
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
     * @return array{0: list<array{key: string|int, values: array<string, mixed>}>, 1: list<array<string, mixed>>}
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

            [$values, $shown] = $this->readItem($schema, is_array($item) ? $item : []);
            $state[] = ['key' => $key, 'values' => $values];
            $listing[] = [self::NUMBER => count($state), ...$shown];
        }

        return [$state, $listing];
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function readItem(Schema $schema, array $item): array
    {
        $values = [];
        $shown = [];
        $readOnly = [];

        foreach ($this->fieldsOf($schema) as $field => $component) {
            if (! $this->isForThePrompt($component)) {
                continue;
            }

            $value = $this->stateIn($item, $field);
            $canChange = $this->canChange($component, $field);
            $nested = $canChange ? $this->nested($this->itemFactories()[$field]) : null;

            if ($nested?->write()->updates()) {
                // That of this item, not of the template.
                [$values[$field], $shown[$this->answerKey($field)]] = $this->nested($this->factoryFor($component, $field))?->readExisting() ?? [[], []];

                continue;
            }

            if ($canChange) {
                $values[$field] = $nested === null ? $value : null;
            }

            if ($canChange && $nested === null) {
                $shown[$this->answerKey($field)] = $this->itemFactories()[$field]->toAiValue($value);
            } elseif (($context = $this->contextOfField($component, $field, $value)) !== null) {
                $readOnly[$this->labelOf($component, $field)] = $context;
            }
        }

        return [$values, $readOnly === [] ? $shown : [...$shown, self::READ_ONLY => $readOnly]];
    }

    /** Whether the AI fills this field, and it can be filled in this item as well. */
    private function canChange(Field $component, string $field): bool
    {
        return isset($this->itemFactories()[$field])
            && ($this->targets?->isCustom($this->pathTo($field)) || $this->whyNotFilled($component) === null);
    }

    /** @param  array<array-key, mixed>  $item */
    private function stateIn(array $item, string $field): mixed
    {
        return $item[$field] ?? data_get($item, $field);
    }

    /**
     * @param  list<array{key: string|int, values: array<string, mixed>}>  $existing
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
            $changes = $this->changesOf($answer, $item['values']);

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
    private function changesOf(array $answer, array $values): array
    {
        $changes = [];

        foreach ($this->itemFactories() as $field => $factory) {
            $key = $this->answerKey($field);

            if (! array_key_exists($key, $answer) || ! array_key_exists($field, $values)) {
                continue;
            }

            $value = $answer[$key];
            $nested = $this->nested($factory);

            if ($value === null && ! $this->canBeEmptied($field)) {
                continue;
            }

            try {
                if ($nested !== null) {
                    $change = $nested->write()->updates() ? $nested->toChanges($value, $values[$field]) : $nested->toNewItems($value);

                    if ($change !== []) {
                        $changes[$field] = $change;
                    }

                    continue;
                }

                $to = $value === null ? $this->emptyState($field) : $factory->toFormValue($value);

                // Compared as the AI sees them: the same text can have another state.
                if (! $this->isSame($factory->toAiValue($values[$field]), $factory->toAiValue($to))) {
                    $changes[$field] = ['from' => $values[$field], 'to' => $to];
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $changes;
    }

    private function emptyState(string $field): mixed
    {
        try {
            return $this->itemFactories()[$field]->toFormValue(null);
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

        $new = $formValue['added'] ?? [];

        // Not without new items: it drops the blank ones.
        $result = $new === [] ? new WriteResult : $this->addNewItems($new);

        if ($changed > 0 && $new === []) {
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
        $components = $this->fieldsOf($item);
        $changed = $skipped = $didNotFit = 0;

        foreach ($changes as $field => $change) {
            $component = $components[$field] ?? null;

            if ($component === null || ! $this->canChange($component, $field)) {
                $skipped++;

                continue;
            }

            $factory = $this->factoryFor($component, $field);

            if ($this->nested($factory) !== null) {
                $result = $factory->writeState($change, $this->setterOf($component));
                $changed += (int) $result->changed + $result->added;
                $skipped += $result->skipped;
                $didNotFit += $result->didNotFit;
            } elseif ($this->isSame($this->stateIn($state, $field), $change['from'])) {
                $factory?->writeState($change['to'], $this->setterOf($component));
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

        foreach ($formValue['changed'] ?? [] as $key => $changes) {
            foreach ($changes as $field => $value) {
                $factory = $factories[$field];

                if ($this->nested($factory) !== null) {
                    $formValue['changed'][$key][$field] = $factory->mapValues($value, "{$path}.{$field}", $change);
                } else {
                    $formValue['changed'][$key][$field]['to'] = $factory->mapValues($value['to'], "{$path}.{$field}", $change);
                }
            }
        }

        $formValue['added'] = $this->mapItems($formValue['added'] ?? [], $path, $change);

        return $formValue;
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

                $factory = $this->itemFactories()[$field];
                $label = $this->labelOf($component, $field);

                $fields[] = $this->nested($factory) !== null
                    ? ['label' => $label, 'items' => $this->nested($this->factoryFor($component, $field))?->previewOf($change)]
                    : ['label' => $label, 'from' => $this->textOf($factory, $change['from']), 'to' => $this->textOf($factory, $change['to'])];
            }

            $previews[] = ['title' => trim("{$number}. {$this->summaryOf($state)}"), 'fields' => $fields];
        }

        return $previews;
    }
}
