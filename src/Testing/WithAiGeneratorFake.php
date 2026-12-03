<?php

namespace Statikbe\FilamentSolaris\Testing;

trait WithAiGeneratorFake
{
    /**
     * @after
     */
    protected function resetAiGeneratorFake(): void
    {
        AiGeneratorFake::reset();
    }
}
