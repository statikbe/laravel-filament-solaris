<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/**
 * Handles every row of one AI call at once. Resolved from the container; a
 * throw is reported as failed rows.
 */
interface ChunkHandler
{
    /** @param array<int, RowResult> $rows */
    public function handle(array $rows): mixed;
}
