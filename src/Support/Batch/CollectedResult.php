<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Database\Eloquent\Model;

/**
 * One collected result of an accepted row: its position in the run, an optional
 * key, a JSON-safe value (nested models already reduced to references) and the
 * record it belongs to, if any. Build it through ResultValue.
 */
final readonly class CollectedResult
{
    public function __construct(
        public int $index,
        public ?string $key,
        public mixed $value,
        public ?Model $subject,
    ) {}
}
