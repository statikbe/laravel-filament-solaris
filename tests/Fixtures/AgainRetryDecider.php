<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\RetryDecider;
use Throwable;

/** Retries only an exception whose message is "again". */
class AgainRetryDecider implements RetryDecider
{
    public function shouldRetry(Throwable $e): bool
    {
        return $e->getMessage() === 'again';
    }
}
