<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/**
 * Restores what a staged run's stored config cannot carry (spec 60) — closure
 * handlers, write hooks and sanitizers, a prompt closure over the rows, tools,
 * local attachments, tenant settings — when the review page or the queue
 * rebuilds the generator with {@see AiGenerator::fromStagedRun()}, and decides
 * who may review the run. Registered with {@see AiGenerator::reviewUsing()};
 * resolved from the container.
 */
interface StagedRunConfigurator
{
    /**
     * Called on the generator rebuilt from the run's stored config; return it
     * (or the same generator, further configured). A destination left out of the
     * stored config (a closure handler or hook) is set here with ->resultsTo().
     */
    public function configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator;

    /**
     * Whether the user may review the run (see, refine, approve, discard). Without
     * a configurator only the user who staged the run may.
     */
    public function canReview(Authenticatable $user, SolarisBatchRun $run): bool;
}
