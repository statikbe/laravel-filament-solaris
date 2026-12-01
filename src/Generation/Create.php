<?php

namespace Statikbe\FilamentSolaris\Generation;

use Statikbe\FilamentSolaris\Generation\Concerns\CollectsResults;
use Statikbe\FilamentSolaris\Generation\Concerns\HasWriteHooks;

final class Create
{
    use CollectsResults;
    use HasWriteHooks;

    public static function records(): self
    {
        return new self;
    }
}
