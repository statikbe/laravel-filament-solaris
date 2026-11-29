<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

class ThrowingRowHandler implements RowHandler
{
    public static int $calls = 0;

    public static function reset(): void
    {
        self::$calls = 0;
    }

    public function handle(RowResult $row): mixed
    {
        self::$calls++;

        throw new RuntimeException('handler failed');
    }
}
