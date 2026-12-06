<?php

namespace Statikbe\FilamentSolaris\Tests\Providers;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Tests\Concerns\WithReviewsPanel;

/**
 * A panel with the Solaris review pages enabled (spec 60), for the tests that
 * use {@see WithReviewsPanel}.
 */
class ReviewsPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('reviews')
            ->path('reviews')
            ->plugin(
                FilamentSolarisPlugin::make()
                    ->reviews()
                    ->reviewsNavigationGroup('AI')
                    ->reviewsNavigationLabel('Checks')
                    ->reviewsNavigationIcon(Heroicon::OutlinedBeaker)
                    ->reviewsNavigationSort(7),
            )
            ->middleware(self::middleware())
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /** @return array<int, class-string> */
    public static function middleware(): array
    {
        return [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            AuthenticateSession::class,
            ShareErrorsFromSession::class,
            VerifyCsrfToken::class,
            SubstituteBindings::class,
            DisableBladeIconComponents::class,
            DispatchServingFilamentEvent::class,
        ];
    }
}
