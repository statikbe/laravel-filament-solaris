<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/** A faulty configurator: its canReview() throws (spec 60 — one bad run must not break the listings). */
class ThrowingStagedRunConfigurator implements StagedRunConfigurator
{
    public function configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator
    {
        return $generator;
    }

    public function canReview(Authenticatable $user, SolarisBatchRun $run): bool
    {
        throw new RuntimeException('configurator exploded');
    }
}
