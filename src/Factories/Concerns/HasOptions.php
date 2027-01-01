<?php

namespace Statikbe\FilamentSolaris\Factories\Concerns;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Statikbe\FilamentSolaris\Concerns\HasTargetFields;
use Statikbe\FilamentSolaris\Events\SolarisOptionMatched;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Support\SolarisPromptLogger;
use Statikbe\FilamentSolaris\Support\TargetFactories;

trait HasOptions
{
    /** Against a select on a huge table; narrow such a one with a targetScope(). */
    private const MAX_LOADED_OPTIONS = 10000;

    /** @var array<string|int, string>|null loaded once: every item of a repeater asks for them */
    private ?array $resolvedOptions = null;

    /**
     * Per-factory fuzzy override (null = fall back to config).
     */
    protected ?bool $fuzzyEnabled = null;

    protected ?float $fuzzyThreshold = null;

    /** @internal */
    public function configure(TargetFactories $targets, string $path): static
    {
        $this->fuzzyEnabled = $targets->fuzzyMatching($path) ?? $this->fuzzyEnabled;
        $this->fuzzyThreshold = $targets->fuzzyThreshold($path) ?? $this->fuzzyThreshold;

        return $this;
    }

    /**
     * Enable or disable the Levenshtein fuzzy fallback for this field.
     *
     * Set false on high-stakes Selects where a wrong-but-plausible match is
     * worse than leaving the value unmatched. Applied by the action via
     * {@see HasTargetFields::targetFuzzyMatching()}.
     */
    public function fuzzyMatching(?bool $enabled = true): static
    {
        $this->fuzzyEnabled = $enabled;

        return $this;
    }

    /**
     * Override the fuzzy-match threshold (edit distance as a fraction of the
     * longer string) for this field.
     */
    public function fuzzyThreshold(?float $ratio): static
    {
        $this->fuzzyThreshold = $ratio;

        return $this;
    }

    protected function resolvedFuzzyEnabled(): bool
    {
        return $this->fuzzyEnabled ?? FilamentSolaris::config()->isOptionFuzzyMatchingEnabled();
    }

    protected function resolvedFuzzyThreshold(): float
    {
        return $this->fuzzyThreshold ?? FilamentSolaris::config()->getOptionFuzzyThreshold();
    }

    /** Related records are loaded once for all items; other options can depend on a field of the item. */
    public function forItem(Component $component): static
    {
        $factory = parent::forItem($component);

        if (! method_exists($component, 'hasRelationship') || ! $component->hasRelationship()) {
            $factory->resolvedOptions = null;
        }

        return $factory;
    }

    /** The keys as strings, as the schema lists them. */
    public function toAiValue(mixed $state): mixed
    {
        return match (true) {
            is_array($state) => array_map(strval(...), array_values($state)),
            is_int($state) => (string) $state,
            default => $state,
        };
    }

    /**
     * Resolve options from the component.
     *
     * @return array<string|int, string> Key => label pairs
     */
    protected function resolveOptions(): array
    {
        return $this->resolvedOptions ??= $this->loadOptions();
    }

    /** @return array<string|int, string> */
    private function loadOptions(): array
    {
        $component = $this->component;

        if (! method_exists($component, 'getOptions')) {
            return [];
        }

        // A searchable select loads no options until the user types, or the first ones. A copy
        // that preloads them all does so through the field's own query: what the user may pick.
        if ($component instanceof Select && $component->hasRelationship() && $component->isSearchable()) {
            $component = $component->getClone()->preload()->optionsLimit(self::MAX_LOADED_OPTIONS);
        }

        /** @var array<string|int, string> $options */
        $options = $component->getOptions();
        $relationship = method_exists($component, 'getRelationship') ? $component->getRelationship() : null;

        if (! empty($options)) {
            // Filament loaded them, with the field's own query; the scope narrows them further.
            return $this->scope === null || ! $relationship
                ? $options
                : array_intersect_key($options, array_flip($this->scopedKeys($relationship)));
        }

        // Try relationship-based options
        if ($relationship) {
            $query = $relationship->getQuery();

            if ($this->scope) {
                $query = ($this->scope)($query);
            }

            /** @var string $titleAttribute */
            $titleAttribute = $component->getRelationshipTitleAttribute(); // @phpstan-ignore method.notFound

            return $query->pluck($titleAttribute, $query->getModel()->getKeyName())->all();
        }

        return [];
    }

    /**
     * The option keys of the related records the scope lets through.
     *
     * @return array<int, string|int>
     */
    private function scopedKeys(Relation $relationship): array
    {
        $related = $relationship->getRelated();

        // A relation can have a key of its own, which the options are keyed by then.
        $key = match (true) {
            $relationship instanceof BelongsTo => $relationship->getOwnerKeyName(),
            $relationship instanceof BelongsToMany => $relationship->getRelatedKeyName(),
            default => $related->getKeyName(),
        };

        return ($this->scope)($related->newQuery())->pluck($related->qualifyColumn($key))->all();
    }

    /**
     * Resolve an AI value to the best matching option key.
     *
     * Uses a 6-step priority chain: exact key → exact label → case-insensitive
     * → substring → length-relative Levenshtein → raw value. The two inexact
     * steps (substring, fuzzy) dispatch {@see SolarisOptionMatched} so apps can
     * detect misclassification in production.
     *
     * @param  array<string|int, string>  $options  Key => label pairs
     */
    protected function resolveOptionKey(mixed $aiValue, array $options): mixed
    {
        if ($aiValue === null || $aiValue === '' || is_array($aiValue)) {
            return $aiValue;
        }

        // 1. Exact key match (before string cast to preserve type)
        if (array_key_exists($aiValue, $options)) {
            return $aiValue;
        }

        $aiValue = (string) $aiValue;

        // Exact key match after string cast (e.g. int key as string)
        if (array_key_exists($aiValue, $options)) {
            return $aiValue;
        }

        // Also check numeric keys (string "42" → int 42)
        if (is_numeric($aiValue) && array_key_exists((int) $aiValue, $options)) {
            return (int) $aiValue;
        }

        // 2. Exact label match (reverse lookup)
        $flipped = array_flip($options);
        if (isset($flipped[$aiValue])) {
            return $flipped[$aiValue];
        }

        // 3. Case-insensitive label match
        $lowerValue = mb_strtolower($aiValue);
        foreach ($options as $key => $label) {
            if (mb_strtolower($label) === $lowerValue) {
                return $key;
            }
        }

        // 4. Substring match
        foreach ($options as $key => $label) {
            if (str_contains(mb_strtolower($label), $lowerValue)) {
                $this->reportInexactMatch($aiValue, $key, $label, 'substring', null);

                return $key;
            }
        }

        // 5. Length-relative Levenshtein fuzzy match
        [$fuzzyKey, $distance] = $this->fuzzyMatch($aiValue, $options);
        if ($fuzzyKey !== null) {
            $this->reportInexactMatch($aiValue, $fuzzyKey, $options[$fuzzyKey], 'fuzzy', $distance);

            return $fuzzyKey;
        }

        // 6. No match → return raw value
        return $aiValue;
    }

    /**
     * Perform fuzzy matching using a length-relative Levenshtein distance.
     *
     * The allowed edit distance scales with the longer string: a short label
     * needs a near-exact match (one edit on "cat" → "car" flips meaning),
     * while a long label tolerates proportionally more typos. Values/labels
     * shorter than the configured minimum are skipped entirely, and the whole
     * step is a no-op when fuzzy matching is disabled for this field.
     *
     * @param  array<string|int, string>  $options  Key => label pairs
     * @return array{0: string|int|null, 1: int|null} [matched key, distance] or [null, null]
     */
    protected function fuzzyMatch(string $aiValue, array $options): array
    {
        if (! $this->resolvedFuzzyEnabled()) {
            return [null, null];
        }

        $lowerValue = mb_strtolower($aiValue);
        $ratio = $this->resolvedFuzzyThreshold();
        $minLength = FilamentSolaris::config()->getOptionFuzzyMinLength();
        $bestKey = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($options as $key => $label) {
            $lowerLabel = mb_strtolower($label);
            $maxLength = max(mb_strlen($lowerValue), mb_strlen($lowerLabel));

            if ($maxLength < $minLength) {
                continue;
            }

            $distance = levenshtein($lowerValue, $lowerLabel);
            $allowed = max(1, (int) floor($maxLength * $ratio));

            if ($distance <= $allowed && $distance < $bestDistance) {
                $bestDistance = $distance;
                $bestKey = $key;
            }
        }

        return [$bestKey, $bestKey === null ? null : $bestDistance];
    }

    /**
     * Dispatch a {@see SolarisOptionMatched} event (and dev log) for an inexact
     * resolution so consumers can detect potential misclassification.
     *
     * @param  'substring'|'fuzzy'  $strategy
     */
    protected function reportInexactMatch(
        string $aiValue,
        string|int $matchedKey,
        string $matchedLabel,
        string $strategy,
        ?int $distance,
    ): void {
        $field = method_exists($this->component, 'getName')
            ? $this->component->getName()
            : null;

        SolarisOptionMatched::dispatch(
            $field,
            $this->component::class,
            $aiValue,
            $matchedKey,
            $matchedLabel,
            $strategy,
            $distance,
        );

        SolarisPromptLogger::logOptionMatch($field, $aiValue, $matchedKey, $matchedLabel, $strategy, $distance);
    }
}
