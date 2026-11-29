<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Contracts\Config\Repository;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

/** An afterWritten hook with a container-resolved constructor dependency. */
class AfterWrittenWithDependency implements AfterWritten
{
    /** @var array<int, array{0: mixed, 1: mixed}> */
    public static array $received = [];

    public function __construct(private Repository $config) {}

    public static function reset(): void
    {
        self::$received = [];
    }

    public function handle(WrittenRecord $record): void
    {
        self::$received[] = [$record->identifier, $this->config->get('app.name')];
    }
}
