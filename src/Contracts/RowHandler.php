<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/**
 * Handles one generated row. Resolved from the container; a throw is reported
 * as a failed row.
 */
interface RowHandler
{
    public function handle(RowResult $row): mixed;
}
