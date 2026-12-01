<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/** Throws RuntimeException('again') for the first $failures calls, then succeeds. Records every call. */
class FlakyRowHandler implements RowHandler
{
    public static int $failures = 1;

    /** @var array<int, RowResult> */
    public static array $received = [];

    public static function reset(int $failures = 1): void
    {
        self::$failures = $failures;
        self::$received = [];
    }

    public function handle(RowResult $row): mixed
    {
        self::$received[] = $row;

        if (count(self::$received) <= self::$failures) {
            throw new RuntimeException('again');
        }

        return null;
    }
}
