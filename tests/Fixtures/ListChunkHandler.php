<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/** Returns one item per row, in row order, so the return is spread over the chunk. */
class ListChunkHandler implements ChunkHandler
{
    /** @param array<int, RowResult> $rows */
    public function handle(array $rows): mixed
    {
        return array_map(fn (RowResult $row): string => 'row-'.$row->index, $rows);
    }
}
