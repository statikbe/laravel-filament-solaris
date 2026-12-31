<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/** A configurator that asks the default guard who is signed in, rather than the user it is given. */
class SignedInStagedRunConfigurator implements StagedRunConfigurator
{
    public function configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator
    {
        return $generator;
    }

    public function canReview(Authenticatable $user, SolarisBatchRun $run): bool
    {
        return auth()->user()?->getAuthIdentifier() === $user->getAuthIdentifier();
    }
}
