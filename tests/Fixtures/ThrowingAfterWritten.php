<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

class ThrowingAfterWritten implements AfterWritten
{
    public static int $calls = 0;

    public static function reset(): void
    {
        self::$calls = 0;
    }

    public function handle(WrittenRecord $record): void
    {
        self::$calls++;

        throw new RuntimeException('hook boom');
    }
}
