<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;

/**
 * The collected results a {@see BatchSummary} carries (spec 56): the first
 * `batch_tracking.results.summary_limit` ordered by index, plus whether more
 * exist. Callers only ask when the run collected, so a run with collection off
 * never touches the results table.
 */
final class SummaryResults
{
    /**
     * A tracked / queued run's stored results, subject eager-loaded. Fetches one
     * row past the limit to tell whether the list is truncated.
     *
     * @return array{0: array<int, SolarisBatchResult>, 1: bool}
     */
    public static function fromTable(string $runId): array
    {
        $limit = self::limit();

        $results = SolarisBatchResult::query()
            ->where('batch_run_id', $runId)
            ->orderBy('index')
            ->orderBy('id')
            ->limit($limit + 1)
            ->with('subject')
            ->get()
            ->all();

        return self::cap($results, $limit);
    }

    /**
     * An untracked inline run's in-memory results, ordered by index.
     *
     * @param  array<int, CollectedResult>  $results
     * @return array{0: array<int, CollectedResult>, 1: bool}
     */
    public static function fromMemory(array $results): array
    {
        usort($results, static fn (CollectedResult $a, CollectedResult $b): int => $a->index <=> $b->index);

        return self::cap($results, self::limit());
    }

    /**
     * @template T
     *
     * @param  array<int, T>  $results
     * @return array{0: array<int, T>, 1: bool}
     */
    private static function cap(array $results, int $limit): array
    {
        return [array_slice($results, 0, $limit), count($results) > $limit];
    }

    private static function limit(): int
    {
        return max(0, FilamentSolaris::config()->getResultsSummaryLimit());
    }
}
