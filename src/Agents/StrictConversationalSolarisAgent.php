<?php

namespace Statikbe\FilamentSolaris\Agents;

use Laravel\Ai\Attributes\Strict;
use Statikbe\FilamentSolaris\Agents\Concerns\AnswersStrictly;

/** A {@see ConversationalSolarisAgent} whose schema the provider has to follow (spec 73). */
#[Strict]
class StrictConversationalSolarisAgent extends ConversationalSolarisAgent
{
    use AnswersStrictly;
}
