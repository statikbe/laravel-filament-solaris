<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Throwable;

/**
 * Where a staged run is reviewed (spec 60): the URL the "ready for review"
 * notification links to. Nothing resolves one by default, so the notification
 * has no link; the plugin's review pages register a resolver when they are
 * enabled, and an app may register its own.
 */
final class StagedRunReviewUrl
{
    /** @var (Closure(SolarisBatchRun): ?string)|null */
    private static ?Closure $resolver = null;

    /**
     * @param  (Closure(SolarisBatchRun): ?string)|null  $resolver  null removes it
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * The run's review URL, or null when no resolver is registered or it gives
     * none. A resolver that throws is reported and gives none: a missing link
     * never stops the notification.
     */
    public static function for(SolarisBatchRun $run): ?string
    {
        if (self::$resolver === null) {
            return null;
        }

        try {
            $url = (self::$resolver)($run);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }
}
