<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Throwable;

/**
 * Where a staged run is reviewed (spec 60): the URL the "ready for review"
 * notification links to. An app may register its own resolver; without one,
 * the plugin's review page is used when a panel enables it
 * ({@see ReviewRun::urlFor()} — it looks the panels up itself, so it works in
 * the queue worker that sends the notification too), else there is no link.
 */
final class StagedRunReviewUrl
{
    /** @var (Closure(SolarisBatchRun): ?string)|null */
    private static ?Closure $resolver = null;

    /**
     * @param  (Closure(SolarisBatchRun): ?string)|null  $resolver  null goes back to the plugin's review page
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * The run's review URL from the app's resolver, else the plugin's review
     * page, or null when neither gives one. A resolver that throws is reported
     * and gives none: a missing link never stops the notification.
     *
     * With a `$viewer` (the signed-in user of a real request, e.g. Resume) the
     * plugin's page is only used on a panel that user may open — its
     * visibility gate included ({@see ReviewRun::urlFor()}); an app resolver
     * owns its own access rules.
     */
    public static function for(SolarisBatchRun $run, ?Authenticatable $viewer = null): ?string
    {
        $resolver = self::$resolver ?? fn (SolarisBatchRun $run): ?string => ReviewRun::urlFor($run, $viewer);

        try {
            $url = $resolver($run);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }
}
