<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Database\Eloquent\Model;

/**
 * A row that was successfully written, handed to afterWritten hooks.
 *
 * Holds a live Eloquent model: it must never be serialised (queued, cached or
 * stored). `metadata` is always [] on the generate side for now.
 */
final readonly class WrittenRecord
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public mixed $identifier,
        public Model $model,
        public mixed $input = null,
        public array $metadata = [],
    ) {}
}
