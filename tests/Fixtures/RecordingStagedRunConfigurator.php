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

    /** @var array<int, string> ids of the users canReview() lets in (none by default) */
    public static array $reviewers = [];

    /** @var (Closure(Authenticatable, SolarisBatchRun): bool)|null replaces the check when set */
    public static ?Closure $canReviewUsing = null;

    public static function reset(): void
    {
        self::$canReviewUsing = null;
        self::$configure = null;
        self::$configuredRuns = [];
        self::$reviewers = [];
    }

    public function configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator
    {
        self::$configuredRuns[] = $run->id;

        return self::$configure === null ? $generator : (self::$configure)($generator, $run);
    }

    public function canReview(Authenticatable $user, SolarisBatchRun $run): bool
    {
        if (self::$canReviewUsing !== null) {
            return (self::$canReviewUsing)($user, $run);
        }

        return self::$reviewers !== [] && in_array((string) $user->getAuthIdentifier(), self::$reviewers, true);
    }
}
