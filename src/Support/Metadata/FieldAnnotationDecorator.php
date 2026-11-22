<?php

namespace Statikbe\FilamentSolaris\Support\Metadata;

use Closure;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use LogicException;
use Statikbe\FilamentSolaris\Concerns\InteractsWithSolarisPreview;

/**
 * Wraps the hint slots of a schema's fields with closures that merge a
 * stored {@see FieldAnnotation} into the consumer's own hint (spec 47 §4–5).
 *
 * Filament rebuilds schemas on every request and clones repeater / builder
 * items from their template child schema on every `getItems()` call, so the
 * template fields are wrapped and each closure finds its annotation through
 * the evaluating component's own state path.
 *
 * @internal Called by {@see InteractsWithSolarisPreview}.
 */
final class FieldAnnotationDecorator
{
    private const string MARKER = 'solaris.annotated';

    /**
     * @param  Closure(Field): ?FieldAnnotation  $lookup  the annotation to show for a field, or null
     */
    public static function decorate(Schema $schema, Closure $lookup): void
    {
        foreach ($schema->getFlatFields(withHidden: true) as $field) {
            if ($field instanceof Repeater) {
                self::decorate($field->getChildSchema(), $lookup);
            }

            if ($field instanceof Builder) {
                foreach ($field->getBlocks() as $block) {
                    self::decorate($block->getChildSchema(), $lookup);
                }
            }

            self::decorateField($field, $lookup);
        }
    }

    /**
     * @param  Closure(Field): ?FieldAnnotation  $lookup
     */
    private static function decorateField(Field $field, Closure $lookup): void
    {
        if ($field->getMeta(self::MARKER)) {
            return;
        }

        $field->meta(self::MARKER, true);

        $raw = self::rawHintConfig($field);

        $field
            ->hint(static function (Field $component) use ($raw, $lookup): string|Htmlable|null {
                $theirs = $component->evaluate($raw['hint']);
                $ours = $lookup($component);

                if ($ours === null) {
                    return $theirs;
                }

                if (blank($theirs)) {
                    return $ours->text;
                }

                return $theirs instanceof Htmlable
                    ? new HtmlString($theirs->toHtml().' · '.e($ours->text))
                    : $theirs.' · '.$ours->text;
            })
            ->hintColor(static fn (Field $component): string|array|null => $component->evaluate($raw['color']) ?? $lookup($component)?->color)
            ->hintIcon(static fn (Field $component): mixed => $component->evaluate($raw['icon']) ?? $lookup($component)?->icon)
            ->hintIconTooltip(static fn (Field $component): ?string => $component->evaluate($raw['tooltip']) ?? $lookup($component)?->tooltip);
    }

    /**
     * The consumer's hint configuration as set — unevaluated, closures intact.
     *
     * Filament's `HasHint` keeps these in protected properties and offers only
     * evaluating getters (`getHint()` etc.), which would freeze a consumer
     * closure to its first result. A closure bound to the field reads them
     * as-is; the guard fails loudly should Filament rename the properties.
     *
     * @return array{hint: mixed, color: mixed, icon: mixed, tooltip: mixed}
     */
    private static function rawHintConfig(Field $field): array
    {
        foreach (['hint', 'hintColor', 'hintIcon', 'hintIconTooltip'] as $property) {
            if (! property_exists($field, $property)) {
                throw new LogicException("Field annotations expect Filament's HasHint to define \${$property}; it no longer does.");
            }
        }

        return (function (): array {
            /** @var Field $this */
            return [
                'hint' => $this->hint,
                'color' => $this->hintColor,
                'icon' => $this->hintIcon,
                'tooltip' => $this->hintIconTooltip,
            ];
        })->call($field);
    }
}
