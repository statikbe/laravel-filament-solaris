<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Support\FactorySchema;

/**
 * Subclass that overrides buildPipelineGenerator() with its own generator
 * and never calls parent:: — the fake must still apply.
 */
class CustomGeneratorAiFormAction extends AiFormAction
{
    public static int $builds = 0;

    protected function buildPipelineGenerator(string $prompt, array $factories, array $sourceData, array $userInput): AiGenerator
    {
        static::$builds++;

        return AiGenerator::make()
            ->prompt($prompt)
            ->schema(FactorySchema::resolver($factories))
            ->eventSource($this->getName(), static::class)
            ->forLivewire($this->getLivewire());
    }
}
