<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/**
 * Handles one generated row. Resolved from the container; a throw is reported
 * as a failed row. Throw a {@see RejectsRow} (e.g. `RowRejected::because('…')`)
 * to reject the row with a reason a reviewer may read (spec 62).
 */
interface RowHandler
{
    public function handle(RowResult $row): mixed;
}
