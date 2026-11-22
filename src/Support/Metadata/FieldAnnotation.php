<?php

namespace Statikbe\FilamentSolaris\Support\Metadata;

use BackedEnum;

/**
 * A form-hint annotation shown next to a field: colour, text, optional icon
 * and tooltip. Plain data that round-trips through an array, so it survives
 * Livewire state (an enum icon is stored as its value plus its class).
 */
final readonly class FieldAnnotation
{
    public function __construct(
        public string $color,
        public string $text,
        public string|BackedEnum|null $icon = null,
        public ?string $tooltip = null,
    ) {}

    /**
     * @return array{color: string, text: string, icon: string|int|null, iconEnum: class-string<BackedEnum>|null, tooltip: string|null}
     */
    public function toArray(): array
    {
        return [
            'color' => $this->color,
            'text' => $this->text,
            'icon' => $this->icon instanceof BackedEnum ? $this->icon->value : $this->icon,
            'iconEnum' => $this->icon instanceof BackedEnum ? $this->icon::class : null,
            'tooltip' => $this->tooltip,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $icon = $data['icon'] ?? null;
        $enum = $data['iconEnum'] ?? null;

        if ($icon !== null && is_string($enum) && is_a($enum, BackedEnum::class, true)) {
            $icon = $enum::from($icon);
        }

        return new self($data['color'], $data['text'], $icon, $data['tooltip'] ?? null);
    }
}
