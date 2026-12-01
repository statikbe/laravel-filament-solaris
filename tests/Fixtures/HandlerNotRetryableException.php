<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\NotRetryable;

class HandlerNotRetryableException extends RuntimeException implements NotRetryable {}
