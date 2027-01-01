<?php

namespace Statikbe\FilamentSolaris\Support;

/**
 * What became of a value a factory wrote, for the message to the user.
 */
final readonly class WriteResult
{
    /**
     * @param  int|null  $changed  existing items that were changed; null when the field was written as a whole
     * @param  int  $added  new items
     * @param  int  $skipped  changes left out because the user changed or deleted the same meanwhile
     * @param  int  $didNotFit  new items left out because the list was full
     */
    public function __construct(
        public ?int $changed = null,
        public int $added = 0,
        public int $skipped = 0,
        public int $didNotFit = 0,
    ) {}
}
