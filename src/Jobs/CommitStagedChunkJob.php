<?php

namespace Statikbe\FilamentSolaris\Jobs;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use LogicException;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchProgressed;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\CompositeBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Throwable;

/**
 * One slice of a queued approve (spec 60): rebuild the generator from the run
 * ({@see AiGenerator::fromStagedRun()}, its configurator restoring handlers,
 * hooks, sanitizers and tools, refused when it does not) and write the slice's
 * staged rows, as stored, through its destination
 * ({@see AiGenerator::commitStagedSlice()}). No AI call. The run's counts,
 * problems and collected results are recorded through a DatabaseBatchSink, as
 * a queued run's are; FinalizeRun completes the run.
 *
 * Only runs against a run being approved on the queue — `Processing` with the
 * `meta.staging.committing` marker {@see AiGenerator::commit()} sets at the
 * claim; anything else (still Staged, staging, finished, a plain run) is
 * reported and left alone. tries = 1: a write is not idempotent. The rows
 * are the ones fixed at the claim (not filtered again); each chunk's staged
 * rows are deleted once written. A job that throws records its unwritten rows
 * as failed (`job failed: …`) and fails, so the run ends Failed with exactly
 * its unwritten rows still staged.
 */
class CommitStagedChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Seconds a commit job may run. Keep it below the queue connection's
     * `retry_after` (90 by default for the database and redis drivers): a job
     * still running past `retry_after` is handed out again, and that duplicate
     * could write the same rows (or finalise the run) while the first still writes.
     */
    public const TIMEOUT_SECONDS = 60;

    public int $tries = 1;

    public int $timeout = self::TIMEOUT_SECONDS;

    /**
     * @param  array<int, int>  $stagedIds  the slice's staged rows (ids on the run's staged records table)
     */
    public function __construct(
        public string $runId,
        public array $stagedIds,
    ) {}

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $run = SolarisBatchRun::find($this->runId);

        if ($run === null || ! self::isCommitting($run)) {
            report(new LogicException("CommitStagedChunkJob: a commit job for run {$this->runId} refused to run, because the run is not being approved on the queue."));

            return;
        }

        try {
            $generator = AiGenerator::fromStagedRun($run);
        } catch (Throwable $e) {
            $this->recordUnwritten($run, $e);

            throw $e;
        }

        $collector = new InMemoryBatchSink;

        $generator->commitStagedSlice($run, $this->stagedIds, new CompositeBatchSink([$collector, new DatabaseBatchSink($run->id)]));

        try {
            SolarisBatchProgressed::dispatch($run->id, $run->action_name, $collector->succeeded(), count($collector->failures()), count($collector->discarded()));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Whether the run is being approved on the queue: claimed by {@see AiGenerator::commit()}, not yet finished. */
    public static function isCommitting(SolarisBatchRun $run): bool
    {
        return $run->status === BatchRunStatus::Processing
            && ($run->meta['staging']['mode'] ?? null) === AiGenerator::STAGING_MODE_QUEUED
            && ($run->meta['staging']['committing'] ?? false) === true;
    }

    /**
     * The generator could not be rebuilt: every row of the slice is failed, keyed
     * on its staged position (a model row on the key it was staged with), so
     * the run's counts add up and the failure report shows them. Never throws.
     */
    private function recordUnwritten(SolarisBatchRun $run, Throwable $e): void
    {
        try {
            $rows = $run->stagedRecords()
                ->whereKey($this->stagedIds)
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            (new DatabaseBatchSink($run->id))->record(new BatchOutcome(0, $rows->map(
                fn (SolarisStagedRecord $row): FailedRecord => new FailedRecord(
                    $row->sourceIdentity() === null ? $row->position : $row->sourceIdentity()[1],
                    'job failed: '.$e->getMessage(),
                    $row->source,
                    isError: true,
                ),
            )->all()));
        } catch (Throwable $internal) {
            report($internal);
        }
    }
}
