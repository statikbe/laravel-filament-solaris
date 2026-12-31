<?php

namespace Statikbe\FilamentSolaris\Generation;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Generation\Concerns\CollectsResults;
use Statikbe\FilamentSolaris\Generation\Concerns\HasWriteHooks;
use Statikbe\FilamentSolaris\Support\PlainValues;

final class Create
{
    use CollectsResults;
    use HasWriteHooks;

    /** @var array<string, mixed> set by {@see fixedAttributes()} */
    private array $fixedAttributes = [];

    public static function records(): self
    {
        return new self;
    }

    /**
     * Your own values for every created record, e.g. `['project_id' => 5]`
     * (spec 70). The AI is not asked for these columns, your value wins over
     * anything it returns and is not sanitized, and it is saved even when the
     * column is not fillable. A review is approved with the values the run
     * started with.
     *
     * Plain values, backed enums and dates; pass a model's key. Every key must be
     * a column of the model's table, checked when the run starts.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException when a value is of another type
     */
    public function fixedAttributes(array $attributes): static
    {
        PlainValues::assert($attributes, 'AiGenerator: ->fixedAttributes()', [BackedEnum::class, DateTimeInterface::class]);

        $this->fixedAttributes = $attributes;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getFixedAttributes(): array
    {
        return $this->fixedAttributes;
    }
}
