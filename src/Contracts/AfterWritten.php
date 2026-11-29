<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

/**
 * Runs after each row a results destination wrote successfully. Resolved from the
 * container; a throw is reported as a hook error and never fails the row.
 */
interface AfterWritten
{
    public function handle(WrittenRecord $record): void;
}
