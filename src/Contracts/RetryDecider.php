<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Throwable;

/**
 * Decides whether a failed handler call should be retried. Resolved from the container.
 */
interface RetryDecider
{
    public function shouldRetry(Throwable $e): bool;
}
