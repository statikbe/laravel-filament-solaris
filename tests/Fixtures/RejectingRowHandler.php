<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

/** Rejects every row whose `name` source column is in $rejected; counts every call. */
class RejectingRowHandler implements RowHandler
{
    public static int $calls = 0;

    /** @var array<int, string> */
    public static array $rejected = [];

    public static function reset(array $rejected = []): void
    {
        self::$calls = 0;
        self::$rejected = $rejected;
    }

    public function handle(RowResult $row): mixed
    {
        self::$calls++;

        $name = is_array($row->source) ? ($row->source['name'] ?? null) : null;

        if (in_array($name, self::$rejected, true)) {
            throw RowRejected::because("A user named {$name} already exists.");
        }

        return null;
    }
}
