<?php

namespace Statikbe\FilamentSolaris\Support;

/**
 * What became of a value a factory wrote, for the message to the user.
 */
final readonly class WriteResult
{
    /**
     * @param  int  $didNotFit  items left out because the list was full
     */
    public function __construct(
        public int $didNotFit = 0,
    ) {}
}
