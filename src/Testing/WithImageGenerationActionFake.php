<?php

namespace Statikbe\FilamentSolaris\Testing;

trait WithImageGenerationActionFake
{
    /**
     * @after
     */
    protected function resetImageGenerationActionFake(): void
    {
        ImageGenerationActionFake::reset();
    }
}
