<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Support\Facades\Log;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

/** The failure log: the `failure_logging` channel, or nothing when that is off. */
final class FailureLog
{
    /** @param  array<string, mixed>  $context */
    public static function warning(string $message, array $context = []): void
    {
        $config = FilamentSolaris::config();

        if (! $config->isFailureLoggingEnabled()) {
            return;
        }

        $channel = $config->getFailureLoggingChannel();

        if ($channel !== null) {
            Log::channel($channel)->warning($message, $context);

            return;
        }

        Log::warning($message, $context);
    }

    /**
     * An AI error of a kind {@see FailureReason} has no text for: the user got the
     * general one. Tells which text to add.
     *
     * @param  array<string, mixed>  $context
     */
    public static function noUserFacingReason(string $exception, array $context): void
    {
        self::warning("FilamentSolaris: no user-facing reason for {$exception}; the general text was shown.", $context);
    }
}
