<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

class RecordingAfterWritten implements AfterWritten
{
    /** @var array<int, WrittenRecord> */
    public static array $received = [];

    public static function reset(): void
    {
        self::$received = [];
    }

    public function handle(WrittenRecord $record): void
    {
        self::$received[] = $record;
    }
}
