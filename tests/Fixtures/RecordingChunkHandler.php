<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

class RecordingChunkHandler implements ChunkHandler
{
    /** @var array<int, array<int, RowResult>> */
    public static array $received = [];

    public static function reset(): void
    {
        self::$received = [];
    }

    /** @param array<int, RowResult> $rows */
    public function handle(array $rows): mixed
    {
        self::$received[] = $rows;

        return null;
    }
}
