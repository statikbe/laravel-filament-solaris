<?php

namespace Statikbe\FilamentSolaris\Tests\Concerns;

use Statikbe\FilamentSolaris\Tests\Providers\ReviewsPanelProvider;
use Statikbe\FilamentSolaris\Tests\Providers\SecondReviewsPanelProvider;
use Statikbe\FilamentSolaris\Tests\Providers\TenantReviewsPanelProvider;

/**
 * Adds panels with the Solaris review pages enabled (spec 60): `reviews`
 * (custom navigation), `teams` (tenancy) and `reviews-b`. Only the tests that use this trait have it, so everywhere else
 * no panel registers the pages.
 */
trait WithReviewsPanel
{
    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), ReviewsPanelProvider::class, TenantReviewsPanelProvider::class, SecondReviewsPanelProvider::class];
    }
}
