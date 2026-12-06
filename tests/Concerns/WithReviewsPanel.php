<?php

namespace Statikbe\FilamentSolaris\Tests\Concerns;

use Statikbe\FilamentSolaris\Tests\Providers\ReviewsPanelProvider;

/**
 * Adds a second panel, `reviews`, with the Solaris review pages enabled
 * (spec 60). Only the tests that use this trait have it, so everywhere else
 * no panel registers the pages.
 */
trait WithReviewsPanel
{
    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), ReviewsPanelProvider::class];
    }
}
