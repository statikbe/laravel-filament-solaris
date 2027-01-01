<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Concerns\UnserializesWithDefaults;

/**
 * Path-agnostic, serializable snapshot of a finished records-loop run handed to
 * every BatchCompletionHandler. Carries COUNTS, not the failure rows — a handler
 * that wants failure detail queries solaris_batch_problems by runId (so it never
 * holds a large run's failures in memory; detail therefore needs a persisted run).
 *
 * `hookErrors` counts afterWritten / afterChunkWritten hook throws; those rows are
 * already in `succeeded`, so `total()` does not add them.
 *
 * `results` (spec 56) holds the first `batch_tracking.results.summary_limit`
 * collected results ordered by index — SolarisBatchResult models (subject
 * eager-loaded) for a tracked / queued run, CollectedResult value objects for an
 * untracked inline run; empty when collection is off. `resultsTruncated` says
 * more exist (query SolarisBatchRun::results() for all of them).
 *
 * `message` (spec 56) is the custom completion title resolved from the run's
 * CompletionMessage before the handlers run; null = the default title.
 *
 * `runData` (spec 70) is the run's private data ({@see AiGenerator::runData()}).
 *
 * `failureReason` (spec 71) says why rows failed, translated, for the user: no
 * exception message. Plain text that can hold the AI's or the app's own words, so
 * escape it in HTML. Null when nothing failed.
 */
final readonly class BatchSummary
{
    use UnserializesWithDefaults;

    /**
     * @param  array<string, mixed>  $userInput
     * @param  array<int, SolarisBatchResult|CollectedResult>  $results  the first `summary_limit` collected results, by index
     * @param  bool  $nothingFound  a run without source rows whose answer held no records (spec 68)
     * @param  array<string, mixed>  $runData
     */
    public function __construct(
        public string $actionName,
        public ?string $runId,
        public int $succeeded,
        public int $failed,
        public int $discarded,
        public BatchRunStatus $status,
        public bool $queued,
        public array $userInput = [],
        public int $hookErrors = 0,
        public array $results = [],
        public bool $resultsTruncated = false,
        public ?string $message = null,
        public bool $nothingFound = false,
        public array $runData = [],
        public ?string $failureReason = null,
    ) {}

    /** A copy carrying `$message` (the custom completion title, spec 56). */
    public function withMessage(?string $message): self
    {
        return new self(
            actionName: $this->actionName,
            runId: $this->runId,
            succeeded: $this->succeeded,
            failed: $this->failed,
            discarded: $this->discarded,
            status: $this->status,
            queued: $this->queued,
            userInput: $this->userInput,
            hookErrors: $this->hookErrors,
            results: $this->results,
            resultsTruncated: $this->resultsTruncated,
            message: $message,
            nothingFound: $this->nothingFound,
            runData: $this->runData,
            failureReason: $this->failureReason,
        );
    }

    public function total(): int
    {
        return $this->succeeded + $this->failed;
    }

    /**
     * Fetch the persisted run row (null for an untracked inline run). A fresh query
     * per call — call once. Detail-only handlers should query solaris_batch_problems
     * by ->runId rather than loading the run just for that.
     */
    public function run(): ?SolarisBatchRun
    {
        return $this->runId === null ? null : SolarisBatchRun::find($this->runId);
    }
}
