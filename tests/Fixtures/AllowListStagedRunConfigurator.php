<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/**
 * A configurator that lets the users whose ids a test lists review a run.
 */
class AllowListStagedRunConfigurator implements StagedRunConfigurator
{
    /** @var array<int, string> */
    public static array $allowed = [];

    public static function reset(): void
    {
        self::$allowed = [];
    }

    public function configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator
    {
        return $generator;
    }

    public function canReview(Authenticatable $user, SolarisBatchRun $run): bool
    {
        return in_array((string) $user->getAuthIdentifier(), self::$allowed, true);
    }
}
