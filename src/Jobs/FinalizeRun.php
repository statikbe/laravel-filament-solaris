<?php

namespace Statikbe\FilamentSolaris\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CompletionHandlerRunner;
use Statikbe\FilamentSolaris\Support\Batch\CompletionMessageResolver;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnStagedRun;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\SummaryResults;

/**
 * Bus ->finally hook: mark the run done (Failed on cancel or job-level failure),
 * fire SolarisBatchCompleted (the event substrate), then run the run's completion
 * handlers (resolved from run.meta) against a queued BatchSummary. The summary
 * carries the run's collected results (spec 56) when run.meta says it collected,
 * and the message of the run's CompletionMessage class (run.meta) when set.
 *
 * A queued staging run (spec 60, status `Staging`) ends `Staged` instead — its
 * rows wait for review, so no completion event or handlers yet (they run when it
 * is approved). It ends `Completed` when there is nothing to review (an
 * empty source, or the AI found no records; spec 68), or `Failed` (cancelled, or a job failed); both fire the completion
 * event. Its user is told in every case ({@see NotifyOnStagedRun}).
 *
 * A queued approve of a staged run (spec 60) finishes like any queued run, then
 * deletes its staged rows when it completed; a failed approve keeps them, as a
 * failed inline commit does (spec 59).
 */
class FinalizeRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $runId,
        public string $actionName,
        public bool $cancelled = false,
        public bool $hasFailures = false,
    ) {}

    public function handle(): void
    {
        $run = $this->run();

        if ($run === null) {
            return;
        }

        if ($run->status === BatchRunStatus::Staging) {
            $this->finishStaging($run);

            return;
        }

        $status = ($this->cancelled || $this->hasFailures) ? BatchRunStatus::Failed : BatchRunStatus::Completed;
        $approved = CommitStagedChunkJob::isCommitting($run);
        $run->markCompleted($status);

        // A queued approve (spec 60) drops its staged rows once written; a failed one keeps them (spec 59).
        if ($approved && $status === BatchRunStatus::Completed) {
            $run->stagedRecords()->delete();
        }

        SolarisBatchCompleted::dispatch($run->id, $run->action_name, $run->succeeded, $run->failed, $run->discarded, $status);

        // Only a run that collected reads the results table.
        [$results, $resultsTruncated] = $run->meta['collect_results'] === true
            ? SummaryResults::fromTable($run->id)
            : [[], false];

        $summary = new BatchSummary(
            actionName: $run->action_name,
            runId: $run->id,
            succeeded: $run->succeeded,
            failed: $run->failed,
            discarded: $run->discarded,
            status: $status,
            queued: true,
            userInput: $run->meta['userInput'],
            hookErrors: SolarisBatchProblem::where('batch_run_id', $run->id)->where('type', 'hook_error')->count(),
            results: $results,
            resultsTruncated: $resultsTruncated,
            // No total: a run without source rows (an approved one got it from its staged rows), or
            // an uncountable source, whose rows always count as succeeded or failed.
            nothingFound: $status === BatchRunStatus::Completed && $run->total === null && $run->succeeded + $run->failed === 0,
            runData: $run->meta['runData'] ?? [],
        );

        $message = $run->meta['completionMessage'];
        $summary = CompletionMessageResolver::apply(is_string($message) ? $message : null, $summary);

        $handlers = CompletionHandlerRunner::resolve($run->meta['completionHandlers']);

        (new CompletionHandlerRunner)->run($handlers, $summary);
    }

    private function finishStaging(SolarisBatchRun $run): void
    {
        // Every row hit the same wall (credits, auth, provider down): nothing to review.
        if ($this->cancelled || $this->hasFailures || $run->stagedRunError() !== null) {
            $this->recordStagedFailures($run);
            $run->refresh();
            $run->markCompleted(BatchRunStatus::Failed);

            SolarisBatchCompleted::dispatch($run->id, $run->action_name, $run->succeeded, $run->failed, $run->discarded, BatchRunStatus::Failed);
        } elseif (! $run->completeWhenNothingFound()) {
            // A from-scratch run learns its total from the staged rows.
            $run->update([
                'status' => BatchRunStatus::Staged,
                'total' => $run->total ?? $run->stagedRecords()->count(),
            ]);
        }

        app(NotifyOnStagedRun::class)->handle($run);
    }

    /**
     * A failed staging run is never reviewed, so its staged failures (AI
     * `failed[]`, failed chunks or calls) join the job failures in the run's
     * failures — the counts and the failure report then match.
     */
    private function recordStagedFailures(SolarisBatchRun $run): void
    {
        $sink = new DatabaseBatchSink($run->id);

        $run->stagedRecords()
            ->where('status', StagedRecordStatus::Failed)
            ->orderBy('position')
            ->orderBy('id')
            ->chunk(500, function ($rows) use ($sink): void {
                $sink->record(new BatchOutcome(0, $rows->map(
                    fn (SolarisStagedRecord $row): FailedRecord => new FailedRecord($row->position, (string) $row->reason, $row->source, $row->is_error),
                )->all()));
            });
    }

    /**
     * Fetch the persisted run row. `runId` is always set for a queued run, so this
     * is null only if the row was deleted before the finally hook fired.
     */
    public function run(): ?SolarisBatchRun
    {
        return SolarisBatchRun::find($this->runId);
    }
}
