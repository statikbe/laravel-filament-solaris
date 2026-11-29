<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

class RecordingRowHandler implements RowHandler
{
    /** @var array<int, RowResult> */
    public static array $received = [];

    public static function reset(): void
    {
        self::$received = [];
    }

    public function handle(RowResult $row): mixed
    {
        self::$received[] = $row;

        return null;
    }
}
