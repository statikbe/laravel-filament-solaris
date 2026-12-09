<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Filament\Models\Contracts\HasName;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;

/**
 * Hand edits of a staged row's proposed values (spec 63), from the run's
 * response schema ({@see AiGenerator::stagedRowEditor()}): which input each
 * field gets, and how a save is applied.
 *
 * Inputs: string → text (a textarea for long text: a schema `maxLength` over
 * {@see LONG_TEXT_MAX_LENGTH}, or a current value over {@see LONG_TEXT_VALUE_LENGTH}
 * characters or with a line break); number / integer → numeric; boolean →
 * toggle; enum → select of its values; arrays, objects and fields the schema
 * doesn't describe → read-only.
 *
 * Saving stores the changed fields only (sanitized like the AI's values, a
 * value the sanitizer turns back into the stored one is no change), adds them
 * to `edited_fields`, drops their metadata, appends an entry to the row's
 * `edits` (its history next to the sent `comments`), and makes a failed row whose values are now complete Ready
 * (its reason moves to the entry). Nothing changed → nothing stored.
 *
 * @internal
 */
final class StagedRowEditor
{
    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const NUMBER = 'number';

    public const INTEGER = 'integer';

    public const BOOLEAN = 'boolean';

    public const ENUM = 'enum';

    /** A schema `maxLength` above this makes a string a long text. */
    public const LONG_TEXT_MAX_LENGTH = 255;

    /** A current value longer than this makes a string a long text. */
    public const LONG_TEXT_VALUE_LENGTH = 80;

    /** The `kind` {@see SolarisStagedRecord::history()} gives a hand edit, so the view can tell it from a comment. */
    public const HISTORY_KIND = 'edit';

    /**
     * @param  array<string, array<string, mixed>>  $properties  field => its JSON schema
     * @param  array<int, string>  $required
     * @param  Closure(): ?SanitizerExecutor  $sanitizers  resolved on save only
     * @param  bool  $canSave  false when the run's sanitizers cannot be put back here (closures without a configurator)
     */
    public function __construct(
        private readonly array $properties,
        private readonly array $required,
        private readonly Closure $sanitizers,
        private readonly bool $canSave = true,
    ) {}

    /**
     * @param  array<string, Type>  $properties  the response schema's properties
     * @param  Closure(): ?SanitizerExecutor  $sanitizers
     */
    public static function fromSchema(array $properties, Closure $sanitizers, bool $canSave = true): self
    {
        $schema = (new JsonSchemaTypeFactory)->object($properties)->toArray();

        return new self(
            array_map(fn (mixed $property): array => (array) $property, (array) ($schema['properties'] ?? [])),
            array_values(array_map('strval', (array) ($schema['required'] ?? []))),
            $sanitizers,
            $canSave,
        );
    }

    public function canSave(): bool
    {
        return $this->canSave;
    }

    /** @return array<int, string> the schema's fields, in its order */
    public function fields(): array
    {
        return array_map('strval', array_keys($this->properties));
    }

    public function isRequired(string $field): bool
    {
        return in_array($field, $this->required, true);
    }

    /** The input a field gets (one of the constants), or null when it is read-only. */
    public function kind(string $field, mixed $value = null): ?string
    {
        $property = $this->properties[$field] ?? null;

        if ($property === null) {
            return null;
        }

        if (is_array($property['enum'] ?? null) && $property['enum'] !== []) {
            return self::ENUM;
        }

        return match ($this->type($property)) {
            'string' => $this->isLongText($property, $value) ? self::TEXTAREA : self::TEXT,
            'number' => self::NUMBER,
            'integer' => self::INTEGER,
            'boolean' => self::BOOLEAN,
            default => null,
        };
    }

    /** @return array<int, mixed> an enum field's allowed values */
    public function enumValues(string $field): array
    {
        return array_values(array_filter((array) ($this->properties[$field]['enum'] ?? []), fn (mixed $v): bool => $v !== null));
    }

    /**
     * A schema constraint of a field (`maxLength`, `minLength`, `minimum`, `maximum`), or null.
     */
    public function constraint(string $field, string $key): int|float|null
    {
        $value = $this->properties[$field][$key] ?? null;

        return is_int($value) || is_float($value) ? $value : null;
    }

    /** A proposed value as its input shows it. */
    public function formValue(string $field, mixed $value): mixed
    {
        return match ($this->kind($field, $value)) {
            self::BOOLEAN => (bool) $value,
            default => $value,
        };
    }

    /**
     * Apply the submitted values (field => input value, already validated) to
     * the row while its run is in review. Returns false when nothing changed
     * or the run left review meanwhile.
     *
     * @param  array<string, mixed>  $values
     */
    public function save(SolarisStagedRecord $row, array $values, ?Authenticatable $editor, ?string $at = null): bool
    {
        $before = $row->proposed ?? [];
        $changes = [];
        $booleans = [];

        foreach ($this->fields() as $field) {
            if (! array_key_exists($field, $values)) {
                continue;
            }

            $old = $before[$field] ?? null;
            $kind = $this->kind($field, $old);

            if ($kind === null) {
                continue;
            }

            $new = $this->cast($field, $kind, $values[$field]);

            // A toggle cannot show "no value": off over a missing value is no change by itself.
            if ($kind === self::BOOLEAN && $old === null && $new === false) {
                $booleans[$field] = false;

                continue;
            }

            if (! self::same($old, $new)) {
                $changes[$field] = $new;
            }
        }

        if ($changes !== [] && ($sanitizers = ($this->sanitizers)()) !== null) {
            $changes = array_filter(
                $sanitizers->execute($changes),
                fn (mixed $new, string $field): bool => ! self::same($before[$field] ?? null, $new),
                ARRAY_FILTER_USE_BOTH,
            );
        }

        if ($changes === []) {
            return false;
        }

        $fixed = false;

        if ($row->reason !== null) {
            // A row that failed is fixed once its values are complete; a required toggle left off counts.
            $proposed = [...$before, ...$changes];
            $missing = array_filter($this->required, fn (string $field): bool => ($proposed[$field] ?? null) === null);
            $fixedWith = array_intersect_key($booleans, array_flip($missing));

            if (count($fixedWith) === count($missing)) {
                $changes = [...$changes, ...$fixedWith];
                $fixed = true;
            }
        }

        $history = [];

        foreach ($changes as $field => $new) {
            $history[$field] = [$before[$field] ?? null, $new];
        }

        $entry = [
            'user_id' => $editor?->getAuthIdentifier(),
            'user_name' => self::editorName($editor),
            'edited_at' => $at ?? now()->toIso8601String(),
            'changes' => $history,
        ];

        $metadata = array_diff_key($row->metadata ?? [], $changes);
        $attributes = [
            'proposed' => [...$before, ...$changes],
            'edited_fields' => array_values(array_unique([...($row->edited_fields ?? []), ...array_keys($changes)])),
            'metadata' => $metadata === [] ? null : $metadata,
        ];

        if ($fixed) {
            $entry['fixed'] = true;
            $entry['reason'] = $row->reason;
            $attributes['reason'] = null;
            $attributes['is_error'] = false;

            if ($row->status === StagedRecordStatus::Failed) {
                $attributes['status'] = StagedRecordStatus::Ready;
            }
        }

        $attributes['edits'] = [...($row->edits ?? []), $entry];

        return $row->updateWhileStaged($attributes);
    }

    /** The editor as the history names them: their Filament name, `name`, `email`, or their id. */
    public static function editorName(?Authenticatable $editor): ?string
    {
        if ($editor === null) {
            return null;
        }

        if ($editor instanceof HasName) {
            return $editor->getFilamentName();
        }

        $name = $editor instanceof Model ? ($editor->getAttribute('name') ?? $editor->getAttribute('email')) : null;

        return filled($name) ? (string) $name : (string) $editor->getAuthIdentifier();
    }

    /** @param  array<string, mixed>  $property */
    private function type(array $property): ?string
    {
        $types = array_values(array_filter((array) ($property['type'] ?? []), fn (mixed $t): bool => $t !== 'null'));

        return is_string($types[0] ?? null) ? $types[0] : null;
    }

    /** @param  array<string, mixed>  $property */
    private function isLongText(array $property, mixed $value): bool
    {
        $max = $property['maxLength'] ?? null;

        return (is_int($max) && $max > self::LONG_TEXT_MAX_LENGTH)
            || (is_string($value) && (mb_strlen($value) > self::LONG_TEXT_VALUE_LENGTH || str_contains($value, "\n")));
    }

    private function cast(string $field, string $kind, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $kind === self::BOOLEAN ? false : null;
        }

        return match ($kind) {
            self::BOOLEAN => (bool) $value,
            self::INTEGER => (int) $value,
            self::NUMBER => is_numeric($value) ? $value + 0 : null,
            // The select sends a string: the schema's own value (an int for an integer enum).
            self::ENUM => collect($this->enumValues($field))->first(fn (mixed $allowed): bool => (string) $allowed === (string) $value),
            default => is_scalar($value) ? (string) $value : null,
        };
    }

    /** Equal values; numbers by value (3 and 3.0 are the same). */
    private static function same(mixed $old, mixed $new): bool
    {
        if (is_int($old) || is_float($old)) {
            return (is_int($new) || is_float($new)) && $old == $new;
        }

        return $old === $new;
    }
}
