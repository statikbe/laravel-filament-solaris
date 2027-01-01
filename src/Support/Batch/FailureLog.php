<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Support\Facades\Log;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Throwable;

/**
 * The failure log: the `failure_logging` channel, or nothing when that is off.
 * Never throws: a log that can't be written must not keep the user from hearing
 * how the run ended.
 */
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

        try {
            $channel === null
                ? Log::warning($message, $context)
                : Log::channel($channel)->warning($message, $context);
        } catch (Throwable $e) {
            self::report($e);
        }
    }

    /** report() writes to a log as well, and throws when that fails. */
    public static function report(Throwable $e): void
    {
        rescue(fn () => report($e), report: false);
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
