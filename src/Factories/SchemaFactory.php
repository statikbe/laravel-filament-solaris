<?php

namespace Statikbe\FilamentSolaris\Factories;

use Closure;
use Filament\Schemas\Components\Component;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;

/**
 * A field whose schema the action gives with `->targetSchema()` (spec 66), for
 * a component without a factory or to ask for something else than its factory does.
 */
final class SchemaFactory extends ComponentFactory
{
    /**
     * @param  Closure(JsonSchemaTypeFactory): mixed  $responseSchema  has to return a {@see Type}
     * @param  (Closure(mixed): mixed)|null  $formValue  the AI's value as the component's state; null when it is that already
     */
    public function __construct(
        Component $component,
        private readonly Closure $responseSchema,
        private readonly ?Closure $formValue = null,
    ) {
        parent::__construct($component);
    }

    public function responseSchema(JsonSchemaTypeFactory $schema): Type
    {
        $type = ($this->responseSchema)($schema);

        if (! $type instanceof Type) {
            throw new InvalidArgumentException('targetSchema(): the closure must return a '.Type::class.', got '.get_debug_type($type).'.');
        }

        $type->required();

        return $this->hint === null ? $type : $type->description($this->buildDescription((string) ($type->toArray()['description'] ?? '')));
    }

    public function toFormValue(mixed $aiValue): mixed
    {
        return $this->formValue === null ? $aiValue : ($this->formValue)($aiValue);
    }

    /** In the AI call, a schema that fails would count as a failed call. */
    public function prepare(string $label, bool $hasPreview): ?string
    {
        $this->responseSchema(new JsonSchemaTypeFactory);

        return null;
    }

    /** The value can be a structure of any kind: every value in it. */
    public function mapValues(mixed $formValue, string $path, Closure $change): mixed
    {
        if (! is_array($formValue)) {
            return $change($path, $formValue);
        }

        array_walk_recursive($formValue, function (mixed &$value) use ($path, $change): void {
            $value = $change($path, $value);
        });

        return $formValue;
    }

    public function toPromptContext(mixed $formValue): string
    {
        return is_array($formValue) || is_bool($formValue)
            ? (string) json_encode($formValue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : (string) $formValue;
    }
}
