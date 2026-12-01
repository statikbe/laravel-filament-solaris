<?php

namespace Statikbe\FilamentSolaris\Contracts;

/**
 * Marker for exceptions that must never be retried by a row handler's retry policy.
 */
interface NotRetryable extends \Throwable {}
