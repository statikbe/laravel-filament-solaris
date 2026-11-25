<?php

namespace Statikbe\FilamentSolaris\Generation;

use InvalidArgumentException;

final class GeneratedRows extends Rows
{
    public function __construct(protected int $count)
    {
        if ($count < 1) {
            throw new InvalidArgumentException('AiGenerator: Rows::generate() needs a count of at least 1.');
        }
    }

    public function getCount(): int
    {
        return $this->count;
    }
}
