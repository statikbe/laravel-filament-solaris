<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/** Returns a JSON value per row: the row's index and its AI output. */
class ValueRowHandler implements RowHandler
{
    public function handle(RowResult $row): mixed
    {
        return ['index' => $row->index, 'output' => $row->output];
    }
}
