<?php

namespace Statikbe\FilamentSolaris\Tests\Providers;

use Filament\Http\Middleware\Authenticate;
use Filament\Panel;
use Filament\PanelProvider;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;

/** A second panel without tenancy with the Solaris review pages enabled (spec 60). */
class SecondReviewsPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('reviews-b')
            ->path('reviews-b')
            ->plugin(FilamentSolarisPlugin::make()->reviews())
            ->middleware(ReviewsPanelProvider::middleware())
            ->authMiddleware([Authenticate::class]);
    }
}
