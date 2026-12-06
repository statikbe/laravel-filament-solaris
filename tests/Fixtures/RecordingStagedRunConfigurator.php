<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/**
 * A configurator whose configure() runs the static closure a test sets.
 */
class RecordingStagedRunConfigurator implements StagedRunConfigurator
{
    /** @var (Closure(AiGenerator, SolarisBatchRun): AiGenerator)|null */
    public static ?Closure $configure = null;

    /** @var array<int, string> */
    public static array $configuredRuns = [];

    public static function reset(): void
    {
        self::$configure = null;
        self::$configuredRuns = [];
    }

    public function configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator
    {
        self::$configuredRuns[] = $run->id;

        return self::$configure === null ? $generator : (self::$configure)($generator, $run);
    }

    public function canReview(Authenticatable $user, SolarisBatchRun $run): bool
    {
        return false;
    }
}
