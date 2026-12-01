<?php

namespace Statikbe\FilamentSolaris\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CompletionHandlerRunner;
use Statikbe\FilamentSolaris\Support\Batch\CompletionMessageResolver;
use Statikbe\FilamentSolaris\Support\Batch\SummaryResults;

/**
 * Bus ->finally hook: mark the run done (Failed on cancel or job-level failure),
 * fire SolarisBatchCompleted (the event substrate), then run the run's completion
 * handlers (resolved from run.meta) against a queued BatchSummary. The summary
 * carries the run's collected results (spec 56) when run.meta says it collected,
 * and the message of the run's CompletionMessage class (run.meta) when set.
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

        $status = ($this->cancelled || $this->hasFailures) ? BatchRunStatus::Failed : BatchRunStatus::Completed;
        $run->markCompleted($status);

        SolarisBatchCompleted::dispatch($run->id, $run->action_name, $run->succeeded, $run->failed, $run->discarded, $status);

        // Only a run that collected reads the results table (an absent flag — also a pre-spec-56 run — means off).
        [$results, $resultsTruncated] = ($run->meta['collect_results'] ?? false) === true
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
            userInput: $run->meta['userInput'] ?? [],
            hookErrors: SolarisBatchProblem::where('batch_run_id', $run->id)->where('type', 'hook_error')->count(),
            results: $results,
            resultsTruncated: $resultsTruncated,
        );

        $message = $run->meta['completionMessage'] ?? null;
        $summary = CompletionMessageResolver::apply(is_string($message) ? $message : null, $summary);

        $handlers = CompletionHandlerRunner::resolve($run->meta['completionHandlers'] ?? null);

        (new CompletionHandlerRunner)->run($handlers, $summary);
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
