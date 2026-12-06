<?php

namespace Statikbe\FilamentSolaris\Tests\Providers;

use Filament\Http\Middleware\Authenticate;
use Filament\Panel;
use Filament\PanelProvider;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewTeam;

/** A panel with tenancy (teams) and the Solaris review pages enabled (spec 60). */
class TenantReviewsPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('teams')
            ->path('teams')
            ->tenant(ReviewTeam::class)
            ->plugin(FilamentSolarisPlugin::make()->reviews())
            ->middleware(ReviewsPanelProvider::middleware())
            ->authMiddleware([Authenticate::class]);
    }
}
