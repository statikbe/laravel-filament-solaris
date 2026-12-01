<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;

/**
 * Writes the title of a run's completion notification (spec 56). Resolved from the
 * container (on the worker for a queued run) after the run, before the completion
 * handlers. A non-empty string becomes {@see BatchSummary::$message}; null or ''
 * keeps the default title.
 */
interface CompletionMessage
{
    /**
     * @param  array<int, SolarisBatchResult|CollectedResult>  $results  the summary's collected results (`$summary->results`)
     */
    public function message(BatchSummary $summary, array $results): ?string;
}
