<?php

namespace Statikbe\FilamentSolaris\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Eloquent\Builder;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;

/**
 * Prune old AiGenerateAction batch runs from the tracking tables, in chunks; their
 * problems, results and staged records cascade via the FK, and their review files
 * (spec 69) are deleted from the disk. Two opt-in windows —
 * the command never deletes without one:
 *  - --days / batch_tracking.database.pruning.after_days: terminal runs
 *    (Completed/Failed/Discarded) finished before the cutoff;
 *  - --staged-days / batch_tracking.database.pruning.staged_after_days: abandoned
 *    Staged runs whose last activity (updated_at) is before the cutoff. Without
 *    this window Staged runs are never pruned.
 *
 * Runs still in progress — Processing, or Staging (a queued staging run, spec
 * 60) — are never pruned by either window.
 */
class PruneBatchRunsCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'solaris:prune-batches
        {--days= : Delete runs finished more than this many days ago (overrides config).}
        {--staged-days= : Delete staged runs idle for more than this many days (overrides config).}
        {--force : Run without the production confirmation prompt.}';

    protected $description = 'Prune old AiGenerateAction batch runs (and their problems, results and staged rows) from the tracking tables.';

    public function handle(): int
    {
        $days = $this->window($this->option('days') ?? FilamentSolaris::config()->getBatchPruneAfterDays());
        $stagedDays = $this->window($this->option('staged-days') ?? FilamentSolaris::config()->getBatchPruneStagedAfterDays());

        if ($days === null && $stagedDays === null) {
            $this->error('No retention window: pass --days / --staged-days or set batch_tracking.database.pruning.after_days / staged_after_days.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $pruned = 0;

        if ($days !== null) {
            $cutoff = now()->subDays($days);
            $this->comment("Pruning batch runs finished before {$cutoff->toDateTimeString()}…");

            $pruned += $this->pruneChunked(fn (): Builder => SolarisBatchRun::query()
                ->whereIn('status', [BatchRunStatus::Completed, BatchRunStatus::Failed, BatchRunStatus::Discarded])
                ->where('finished_at', '<', $cutoff));
        }

        if ($stagedDays !== null) {
            $cutoff = now()->subDays($stagedDays);
            $this->comment("Pruning staged runs idle since before {$cutoff->toDateTimeString()}…");

            $pruned += $this->pruneChunked(fn (): Builder => SolarisBatchRun::query()
                ->where('status', BatchRunStatus::Staged)
                ->where('updated_at', '<', $cutoff));
        }

        $this->info("Pruned {$pruned} batch run(s).");

        return self::SUCCESS;
    }

    private function window(mixed $days): ?int
    {
        return is_numeric($days) && (int) $days > 0 ? (int) $days : null;
    }

    /**
     * @param  callable(): Builder<SolarisBatchRun>  $query
     */
    private function pruneChunked(callable $query): int
    {
        $chunk = FilamentSolaris::config()->getBatchPruneChunk();
        $pruned = 0;

        do {
            $ids = $query()->limit($chunk)->pluck('id');
            $this->deleteReviewFiles($ids->all());

            $deleted = $ids->isEmpty() ? 0 : SolarisBatchRun::whereKey($ids->all())->delete();
            $pruned += $deleted;
        } while ($deleted > 0);

        return $pruned;
    }

    /**
     * The bulk delete fires no model events, so the review files of its runs go
     * first. A folder that cannot be deleted is reported and does not stop the pruning.
     *
     * @param  array<int, string>  $ids
     */
    private function deleteReviewFiles(array $ids): void
    {
        SolarisBatchRun::query()
            ->whereKey($ids)
            ->whereNotNull('meta->'.ReviewFiles::META)
            ->get(['id', 'meta'])
            ->each(function (SolarisBatchRun $run): void {
                (new ReviewFiles)->delete($run);
            });
    }
}
