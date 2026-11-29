<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

/**
 * Runs once per AI call with every row of that call a results destination wrote
 * successfully (never with an empty list). Resolved from the container; a throw
 * is reported as a hook error for each of those rows and never fails them.
 */
interface AfterChunkWritten
{
    /** @param  array<int, WrittenRecord>  $records */
    public function handle(array $records): void;
}
