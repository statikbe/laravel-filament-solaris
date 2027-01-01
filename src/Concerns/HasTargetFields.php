<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Filament\Schemas\Components\Component;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use RuntimeException;
use Statikbe\FilamentSolaris\Enums\RepeaterWrite;
use Statikbe\FilamentSolaris\Factories\ComponentFactory;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Support\TargetFactories;

trait HasTargetFields
{
    /**
     * @var array<string>|Closure
     */
    protected array|Closure $targetFieldNames = [];

    /**
     * @var array<string, Closure>
     */
    protected array $targetScopes = [];

    /**
     * @var array<string, string>
     */
    protected array $targetHints = [];

    /**
     * @var array<string, bool>
     */
    protected array $targetFuzzyEnabled = [];

    /**
     * @var array<string, float>
     */
    protected array $targetFuzzyThresholds = [];

    /** @var array<string, array{0: Closure, 1: ?Closure}> */
    protected array $targetSchemas = [];

    /** @var array<string, class-string<ComponentFactory>|Closure> */
    protected array $targetFactoryOverrides = [];

    /** @var array<string, array<int, string>> */
    protected array $targetItemFields = [];

    /** @var array<string, RepeaterWrite> */
    protected array $targetItemWrites = [];

    /** @var array<string, array{prompt: string, state: array<array-key, mixed>}> what the AI's changes are about, by field: {@see ComponentFactory::startingPoint()} */
    private array $startingPoints = [];

    /**
     * Add a target field. Can be called multiple times.
     */
    public function targetField(string $field): static
    {
        $resolved = value($this->targetFieldNames);
        $resolved[] = $field;
        $this->targetFieldNames = $resolved;

        return $this;
    }

    /**
     * Set multiple target fields at once. Replaces previously set targets.
     *
     * @param  array<string>|Closure  $fields
     */
    public function targetFields(array|Closure $fields): static
    {
        $this->targetFieldNames = $fields;

        return $this;
    }

    /**
     * @return array<string>
     */
    public function getTargetFields(): array
    {
        return $this->evaluate($this->targetFieldNames);
    }

    /**
     * Register a query scope for a target field's factory.
     */
    public function targetScope(string $field, Closure $scope): static
    {
        $this->targetScopes[$field] = $scope;

        return $this;
    }

    /**
     * Set a behavioral hint for a target field's schema description.
     */
    public function targetHint(string $field, string $hint): static
    {
        $this->targetHints[$field] = $hint;

        return $this;
    }

    /**
     * Enable or disable the Levenshtein fuzzy fallback for a Select/CheckboxList
     * target field.
     *
     * Disable it on high-stakes fields where a wrong-but-plausible match is
     * worse than leaving the value unmatched — e.g.
     * `->targetFuzzyMatching('billing_code', false)`.
     */
    public function targetFuzzyMatching(string $field, bool $enabled = true): static
    {
        $this->targetFuzzyEnabled[$field] = $enabled;

        return $this;
    }

    /**
     * Override the fuzzy-match threshold (edit distance as a fraction of the
     * longer string) for a target field — e.g. `->targetFuzzyThreshold('city', 0.15)`
     * for stricter matching.
     */
    public function targetFuzzyThreshold(string $field, float $ratio): static
    {
        $this->targetFuzzyThresholds[$field] = $ratio;

        return $this;
    }

    /**
     * Give the response schema of one target field yourself (spec 66): for a
     * component without a factory, or to ask the AI for something else than its
     * factory does. In a repeater by path: `words.location`.
     *
     * @param  Closure(JsonSchemaTypeFactory): Type  $schema
     * @param  (Closure(mixed): mixed)|null  $formValue  turns the AI's value into the component's state; none when it is that already
     */
    public function targetSchema(string $field, Closure $schema, ?Closure $formValue = null): static
    {
        $this->targetSchemas[$field] = [$schema, $formValue];

        return $this;
    }

    /**
     * Use another factory for one target field (spec 66), in a repeater by path:
     * `words.location`. For a component in many actions, register its factory.
     *
     * @param  class-string<ComponentFactory>|(Closure(Component): ComponentFactory)  $factory  a closure may return an anonymous class
     */
    public function targetFactory(string $field, string|Closure $factory): static
    {
        if (is_string($factory) && ! is_subclass_of($factory, ComponentFactory::class)) {
            throw new InvalidArgumentException("targetFactory('{$field}'): {$factory} is not a ".ComponentFactory::class.'.');
        }

        $this->targetFactoryOverrides[$field] = $factory;

        return $this;
    }

    /**
     * The fields the AI fills in the items of a repeater (spec 66). Default:
     * every field it can. In a nested repeater by path: `words.examples`.
     *
     * @param  array<int, string>  $fields
     */
    public function targetItemFields(string $field, array $fields): static
    {
        $this->targetItemFields[$field] = array_values($fields);

        return $this;
    }

    /**
     * What happens to the items a repeater already has (spec 66): they stay, the
     * AI changes them with {@see RepeaterWrite::Update}, or they go with
     * {@see RepeaterWrite::Replace}. On a relationship repeater the last one
     * deletes their records when the form is saved, so it needs a preview.
     */
    public function targetItems(string $field, RepeaterWrite $write): static
    {
        $this->targetItemWrites[$field] = $write;

        return $this;
    }

    /**
     * {@see HasFormPipeline::findFormComponent()}
     */
    abstract protected function findFormComponent(string $field): ?Component;

    abstract protected function resolveGenerationOptions(): GenerationOptions;

    /**
     * Resolve target factories for all registered target fields.
     *
     * @return array<string, ComponentFactory>
     */
    public function resolveTargetFactories(): array
    {
        $targets = $this->targetFactories();

        $factories = [];

        foreach ($this->getTargetFields() as $field) {
            $component = $this->findFormComponent($field)
                ?? throw new RuntimeException("Component '{$field}' not found in form.");

            $factories[$field] = $targets->make($component, $field)
                ?? throw new RuntimeException('No AI factory registered for '.$component::class.'. Register one via FilamentSolaris::registerFactory(), or use targetSchema() or targetFactory().');
        }

        return $factories;
    }

    private function targetFactories(): TargetFactories
    {
        return new TargetFactories(
            $this->targetScopes,
            $this->targetHints,
            $this->targetFuzzyEnabled,
            $this->targetFuzzyThresholds,
            $this->targetSchemas,
            $this->targetFactoryOverrides,
            $this->targetItemFields,
            $this->targetItemWrites,
            $this->startingPoints,
            fn (): bool => $this->resolveGenerationOptions()->strictSchema === true,
        );
    }

    /**
     * Guard the settings made for target fields by path: a typo would be ignored
     * otherwise, and with it perhaps the choice to keep the items.
     *
     * @throws RuntimeException
     */
    protected function validateTargetPaths(): void
    {
        $settings = [
            'targetSchema' => $this->targetSchemas,
            'targetFactory' => $this->targetFactoryOverrides,
            'targetItemFields' => $this->targetItemFields,
            'targetItems' => $this->targetItemWrites,
        ];

        foreach ($settings as $setter => $paths) {
            foreach (array_keys($paths) as $path) {
                if (! Arr::first($this->getTargetFields(), fn (string $target): bool => $path === $target || str_starts_with($path, $target.'.'), false)) {
                    throw new RuntimeException("{$setter}('{$path}') is not for a target field, or a field of its items.");
                }
            }
        }

        $both = array_key_first(array_intersect_key($this->targetSchemas, $this->targetFactoryOverrides));

        if ($both !== null) {
            throw new RuntimeException("[{$both}] has both targetSchema() and targetFactory(); use one.");
        }
    }
}
