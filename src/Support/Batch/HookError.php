<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

/**
 * A user hook (e.g. afterWritten) that threw for a row whose write itself
 * succeeded. Reported separately from failures: it never changes the
 * succeeded / failed / discarded counters.
 */
final readonly class HookError
{
    public function __construct(
        public mixed $identifier,
        public string $reason,
        public mixed $input = null,
    ) {}
}
