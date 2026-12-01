<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

/**
 * Result of processing one batch: how many writes succeeded and the
 * aggregated failure list (AI-reported failures + silent drops +
 * unmatched identifiers + write errors), plus any collected results.
 */
final readonly class BatchOutcome
{
    /**
     * @param  array<int, FailedRecord>  $failures
     * @param  array<int, DiscardedOutput>  $discarded
     * @param  array<int, HookError>  $hookErrors
     * @param  array<int, CollectedResult>  $results
     */
    public function __construct(
        public int $succeeded,
        public array $failures,
        public array $discarded = [],
        public array $hookErrors = [],
        public array $results = [],
    ) {}
}
