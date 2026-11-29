<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

class RecordingAfterChunkWritten implements AfterChunkWritten
{
    /** @var array<int, array<int, WrittenRecord>> */
    public static array $received = [];

    public static function reset(): void
    {
        self::$received = [];
    }

    /** @param  array<int, WrittenRecord>  $records */
    public function handle(array $records): void
    {
        self::$received[] = $records;
    }
}
