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
 * (spec 69) are deleted from the disk first. A run whose files cannot be deleted
 * is kept, as only its `meta` says where they are; the next prune tries again.
 * Two opt-in windows — the command never deletes without one:
 *  - --days / batch_tracking.database.pruning.after_days: terminal runs
 *    (Completed/Failed/Discarded) finished before the cutoff;
 *  - --staged-days / batch_tracking.database.pruning.staged_after_days: abandoned
 *    Staged runs whose last activity (updated_at) is before the cutoff, and
 *    Processing or Staging runs with review files that are idle just as long:
 *    their process was killed, and nothing else would ever delete those files.
 *    Without this window neither is ever pruned.
 *
 * Runs in progress without review files are never pruned by either window. Those
 * with files stay active while they work, as every queued job touches its run;
 * only an inline staging that runs longer than the window does not.
 */
class PruneBatchRunsCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'solaris:prune-batches
        {--days= : Delete runs finished more than this many days ago (overrides config).}
        {--staged-days= : Delete staged runs, and interrupted runs with review files, idle for more than this many days (overrides config).}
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
        $kept = [];

        if ($days !== null) {
            $cutoff = now()->subDays($days);
            $this->comment("Pruning batch runs finished before {$cutoff->toDateTimeString()}…");

            $pruned += $this->pruneChunked(fn (): Builder => SolarisBatchRun::query()
                ->whereIn('status', [BatchRunStatus::Completed, BatchRunStatus::Failed, BatchRunStatus::Discarded])
                ->where('finished_at', '<', $cutoff), $kept);
        }

        if ($stagedDays !== null) {
            $cutoff = now()->subDays($stagedDays);
            $this->comment("Pruning staged and interrupted runs idle since before {$cutoff->toDateTimeString()}…");

            $pruned += $this->pruneChunked(fn (): Builder => SolarisBatchRun::query()
                ->where(fn (Builder $runs): Builder => $runs
                    ->where('status', BatchRunStatus::Staged)
                    ->orWhere(fn (Builder $interrupted): Builder => $interrupted
                        ->whereIn('status', [BatchRunStatus::Processing, BatchRunStatus::Staging])
                        ->whereNotNull('meta->'.ReviewFiles::META)))
                ->where('updated_at', '<', $cutoff), $kept);
        }

        $this->info("Pruned {$pruned} batch run(s).");

        if ($kept !== []) {
            $this->warn('Kept '.count($kept).' run(s) whose review files could not be deleted; see the reported errors. The next prune tries again.');
        }

        return self::SUCCESS;
    }

    private function window(mixed $days): ?int
    {
        return is_numeric($days) && (int) $days > 0 ? (int) $days : null;
    }

    /**
     * Rows are always deleted through the query again: a run used after it was
     * selected (approved, commented on) no longer matches and stays.
     *
     * @param  callable(): Builder<SolarisBatchRun>  $query
     * @param  array<int, string>  $kept  ids of the runs whose review files could not be deleted, added to
     */
    private function pruneChunked(callable $query, array &$kept): int
    {
        $chunk = FilamentSolaris::config()->getBatchPruneChunk();
        $pruned = 0;

        while (($ids = $query()->whereKeyNot($kept)->limit($chunk)->pluck('id')->all()) !== []) {
            // The bulk delete fires no model events, so runs with review files go one by one.
            $withFiles = $query()->whereKey($ids)->whereNotNull('meta->'.ReviewFiles::META)->pluck('id')->all();

            foreach ($withFiles as $id) {
                // Loaded here, as deleting the previous folders may have taken a while.
                $run = $query()->whereKey($id)->first(['id', 'meta']);

                if ($run === null) {
                    continue;
                }

                if (! (new ReviewFiles)->delete($run)) {
                    $kept[] = $run->id;

                    continue;
                }

                $pruned += $query()->whereKey($id)->delete();
            }

            $pruned += $query()->whereKey(array_diff($ids, $withFiles))->delete();
        }

        return $pruned;
    }
}
