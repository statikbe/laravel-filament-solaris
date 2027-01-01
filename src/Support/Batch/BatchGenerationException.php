<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use RuntimeException;
use Statikbe\FilamentSolaris\Enums\FailureReason;

/**
 * Thrown by a BatchProcessor `generateResponse` closure when the AI call for a
 * batch fails (network/timeout/empty/fake-simulated). The processor catches this
 * specifically and marks the whole batch failed; any other throwable propagates.
 */
class BatchGenerationException extends RuntimeException
{
    /** Set when no previous exception tells why ({@see FailureReason::fromThrowable()}). */
    public ?FailureReason $failureReason = null;

    /** The class of the original exception, when it is not the previous one. */
    public ?string $exception = null;

    public static function because(string $message, FailureReason $reason, ?string $exception = null): self
    {
        $e = new self($message);
        $e->failureReason = $reason;
        $e->exception = $exception;

        return $e;
    }
}
