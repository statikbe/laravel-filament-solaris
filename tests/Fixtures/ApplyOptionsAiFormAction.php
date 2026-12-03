<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;

/**
 * Subclass that overrides applyGenerationOptions(): records each agent it
 * configured, so a test can see the override run on a refinement turn.
 */
class ApplyOptionsAiFormAction extends AiFormAction
{
    /** @var list<class-string> */
    public static array $appliedTo = [];

    protected function applyGenerationOptions(SolarisAgent $agent): void
    {
        static::$appliedTo[] = $agent::class;

        parent::applyGenerationOptions($agent);
    }
}
