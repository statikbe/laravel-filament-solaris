<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use RuntimeException;

/**
 * A throttled job found that another instance of itself already started writing
 * (its "writing started" marker exists). It must fail as a whole — never be
 * recorded as a per-row failure — so the job-level failure handling, which skips
 * rows the other instance already recorded, decides what gets counted.
 */
final class JobInterruptedException extends RuntimeException
{
    public static function afterWritingStarted(): self
    {
        return new self('Solaris job interrupted after writing started; not re-run to avoid duplicate writes.');
    }
}
