<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Actions\AiFormAction;

class ApplyOptionsFormComponent extends ConversationalFormComponent
{
    /**
     * Conversational action whose subclass overrides applyGenerationOptions().
     */
    public function generateWithOptionsOverrideAction(): AiFormAction
    {
        return ApplyOptionsAiFormAction::make('generateWithOptionsOverride')
            ->sourceFields(['title', 'body'])
            ->targetField('summary')
            ->prompt('Summarize the content in one sentence.')
            ->conversational();
    }
}
