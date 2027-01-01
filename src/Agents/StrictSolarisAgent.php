<?php

namespace Statikbe\FilamentSolaris\Agents;

use Laravel\Ai\Attributes\Strict;
use Statikbe\FilamentSolaris\Agents\Concerns\AnswersStrictly;

/** A {@see SolarisAgent} whose schema the provider has to follow (spec 73). */
#[Strict]
class StrictSolarisAgent extends SolarisAgent
{
    use AnswersStrictly;
}
