<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Database\Eloquent\Model;
use Statikbe\FilamentSolaris\Generation\AiGenerator;

/**
 * A row that was successfully written, handed to afterWritten hooks.
 *
 * Holds a live Eloquent model: it must never be serialised (queued, cached or
 * stored). `metadata` holds each written field's metadata (field => keys) when
 * the run asked for `->fieldMetadata()` (spec 61), [] otherwise; Solaris never
 * stores it — keep it here if you need it. `runData` is the run's private data
 * ({@see AiGenerator::runData()}).
 */
final readonly class WrittenRecord
{
    /**
     * @param  array<string, array<string, mixed>>  $metadata
     * @param  array<string, mixed>  $runData
     */
    public function __construct(
        public mixed $identifier,
        public Model $model,
        public mixed $input = null,
        public array $metadata = [],
        public array $runData = [],
    ) {}
}
