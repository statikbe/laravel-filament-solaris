<?php

namespace Statikbe\FilamentSolaris\Support\Batch\Runners;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Files\File;
use LogicException;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchSink;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\CompletionHandlerRunner;
use Statikbe\FilamentSolaris\Support\Batch\CompletionMessageResolver;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\FieldEnvelopes;
use Statikbe\FilamentSolaris\Support\Batch\HookError;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\CompositeBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\SummaryResults;
use Statikbe\FilamentSolaris\Support\UserInputUploads;

/**
 * Runs the records loop in-process and returns a {@see BatchSummary}: drive the
 * {@see BatchProcessor} into an in-memory collector (plus a DatabaseBatchSink for
 * a tracked run), log discarded output, complete + announce a tracked run, then
 * finalize (failure manifest + completion handlers).
 *
 * The inline sibling of {@see QueuedRunner}: the caller resolves config to plain
 * values, the per-batch AI-call closure and the write-back {@see RowTerminal};
 * this owns the lifecycle.
 */
final class InlineRunner
{
    /**
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     * @param  Closure(array<int, array<string, mixed>|Model>): BatchResponse  $generateResponse
     * @param  array<int, class-string>  $completionHandlers
     * @param  array<string, mixed>  $userInput
     * @param  class-string<CompletionMessage>|Closure|null  $completionMessage
     * @param  (Closure(array<string, mixed>|Model, int): ?string)|null  $precheck  fails a row before its AI call (the context-column guard, spec 62)
     * @param  array<string, mixed>  $runData
     */
    public function run(
        string $actionName,
        iterable $rows,
        int $batchSize,
        string $identifierKey,
        Closure $generateResponse,
        RowTerminal $terminal,
        ?SolarisBatchRun $run,
        array $completionHandlers,
        array $userInput,
        string|Closure|null $completionMessage = null,
        ?FieldEnvelopes $envelopes = null,
        ?Closure $precheck = null,
        array $runData = [],
    ): BatchSummary {
        [$collector, $sink] = $this->sinks($run);

        (new BatchProcessor($identifierKey, $generateResponse, $terminal, $sink, $envelopes, $precheck))->process($rows, $batchSize);

        return $this->complete($actionName, $collector, $run, $completionHandlers, $userInput, $completionMessage, runData: $runData);
    }

    /**
     * One call per row: {@see BatchProcessor::processEach()} into the same sinks
     * and lifecycle as {@see run()}. Rows run in source order; each row's files are
     * resolved just before its call. A throwing `$renderPrompt` propagates.
     *
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     * @param  Closure(array<string, mixed>|Model): string  $renderPrompt
     * @param  Closure(array<string, mixed>|Model): array<int, File>  $resolveAttachments
     * @param  Closure(array<string, mixed>|Model, array<int, File>, ?string): mixed  $callOne
     * @param  array<int, class-string>  $completionHandlers
     * @param  array<string, mixed>  $userInput
     * @param  class-string<CompletionMessage>|Closure|null  $completionMessage
     * @param  (Closure(array<string, mixed>|Model, int): ?string)|null  $precheck  fails a row before its prompt, files and AI call (the context-column guard, spec 62)
     * @param  array<string, mixed>  $runData
     */
    public function runEach(
        string $actionName,
        iterable $rows,
        string $identifierKey,
        Closure $renderPrompt,
        Closure $resolveAttachments,
        Closure $callOne,
        RowTerminal $terminal,
        ?SolarisBatchRun $run,
        array $completionHandlers,
        array $userInput,
        string|Closure|null $completionMessage = null,
        ?FieldEnvelopes $envelopes = null,
        ?Closure $precheck = null,
        array $runData = [],
    ): BatchSummary {
        [$collector, $sink] = $this->sinks($run);

        // processEach() never calls the batched response closure; it is only required by the constructor.
        $unused = static fn (): never => throw new LogicException('InlineRunner::runEach() makes no batched AI call.');

        (new BatchProcessor($identifierKey, $unused, $terminal, $sink, $envelopes, $precheck))->processEach($rows, $resolveAttachments, $callOne, renderPrompt: $renderPrompt);

        return $this->complete($actionName, $collector, $run, $completionHandlers, $userInput, $completionMessage, runData: $runData);
    }

    /**
     * Seed-from-scratch create: one structured call (`$generateResponse([])`) whose
     * records are all written through the terminal — no reconciliation, there are
     * no input rows to match against — recorded into the same sinks as {@see run()}.
     *
     * @param  Closure(array<int, array<string, mixed>|Model>): BatchResponse  $generateResponse
     * @param  array<int, class-string>  $completionHandlers
     * @param  array<string, mixed>  $userInput
     * @param  class-string<CompletionMessage>|Closure|null  $completionMessage
     * @param  array<string, mixed>  $runData
     */
    public function runFromScratch(
        string $actionName,
        string $identifierKey,
        Closure $generateResponse,
        RowTerminal $terminal,
        ?SolarisBatchRun $run,
        array $completionHandlers,
        array $userInput,
        string|Closure|null $completionMessage = null,
        ?FieldEnvelopes $envelopes = null,
        array $runData = [],
    ): BatchSummary {
        [$collector, $sink] = $this->sinks($run);

        // writeAll() never calls the response closure; it is only required by the constructor.
        $processor = new BatchProcessor($identifierKey, $generateResponse, $terminal, $sink, $envelopes);
        $response = $generateResponse([]);
        $sink->record($processor->writeAll($response));

        return $this->complete($actionName, $collector, $run, $completionHandlers, $userInput, $completionMessage, $response->isEmpty(), $runData);
    }

    /**
     * Commit a staged run (spec 59): write its already generated chunks through
     * the terminal ({@see BatchProcessor::writeReconciled()}) into the same sinks
     * and lifecycle as {@see run()} — counters, problems, collected results,
     * completion, failure manifest, completion message and handlers. No AI call.
     *
     * @param  iterable<int, array{0: array<int, array{0: mixed, 1: array<string, mixed>|Model|null, 2: array<string, mixed>, 3: int, 4?: array<int, File>, 5?: array<string, array<string, mixed>>}>, 1: array<int, FailedRecord>}>  $chunks  per chunk: [rows to write, rows already failed]
     * @param  array<int, class-string>  $completionHandlers
     * @param  array<string, mixed>  $userInput
     * @param  class-string<CompletionMessage>|Closure|null  $completionMessage
     * @param  array<string, mixed>  $runData
     */
    public function runStaged(
        string $actionName,
        iterable $chunks,
        RowTerminal $terminal,
        SolarisBatchRun $run,
        array $completionHandlers,
        array $userInput,
        string|Closure|null $completionMessage = null,
        array $runData = [],
    ): BatchSummary {
        [$collector, $sink] = $this->sinks($run);

        // writeReconciled() never calls the response closure; it is only required by the constructor.
        $unused = static fn (): never => throw new LogicException('InlineRunner::runStaged() makes no AI call.');
        $processor = new BatchProcessor('_index', $unused, $terminal, $sink);

        foreach ($chunks as [$rows, $failures]) {
            $sink->record($processor->writeReconciled($rows, $failures));
        }

        return $this->complete($actionName, $collector, $run, $completionHandlers, $userInput, $completionMessage, runData: $runData);
    }

    /**
     * The in-memory collector the summary is read from, and the sink outcomes are
     * recorded into (the collector, plus a DatabaseBatchSink for a tracked run).
     *
     * @return array{0: InMemoryBatchSink, 1: BatchSink}
     */
    private function sinks(?SolarisBatchRun $run): array
    {
        $collector = new InMemoryBatchSink;

        return [
            $collector,
            $run === null ? $collector : new CompositeBatchSink([$collector, new DatabaseBatchSink($run->id)]),
        ];
    }

    /**
     * Close out a run whose outcomes were recorded into `$collector`: log discarded
     * output, complete + announce a tracked run, then finalize.
     *
     * @param  array<int, class-string>  $completionHandlers
     * @param  array<string, mixed>  $userInput
     * @param  class-string<CompletionMessage>|Closure|null  $completionMessage
     * @param  array<string, mixed>  $runData
     */
    private function complete(
        string $actionName,
        InMemoryBatchSink $collector,
        ?SolarisBatchRun $run,
        array $completionHandlers,
        array $userInput,
        string|Closure|null $completionMessage,
        bool $nothingFound = false,
        array $runData = [],
    ): BatchSummary {
        foreach ($collector->discarded() as $drop) {
            $this->logToFailureChannel($drop->reason);
        }

        $succeeded = $collector->succeeded();
        $failures = $collector->failures();
        $discarded = count($collector->discarded());

        // Mirror the queued FinalizeRun ordering: complete the run + fire the event
        // (the substrate) before running completion handlers (the strategy), so a
        // tracked run's summary reflects the final Completed status.
        if ($run !== null) {
            $run->markCompleted();
            SolarisBatchCompleted::dispatch(
                $run->id,
                $actionName,
                $succeeded,
                count($failures),
                $discarded,
                BatchRunStatus::Completed,
            );
        }

        [$results, $resultsTruncated] = $this->summaryResults($collector, $run);

        return $this->finalize($actionName, $succeeded, $failures, $discarded, $userInput, $run, $completionHandlers, $collector->hookErrors(), $results, $resultsTruncated, $completionMessage, $nothingFound, $runData);
    }

    /**
     * The summary's collected results (spec 56): none when nothing was collected
     * (collection off — the results table is never queried), the stored rows for
     * a tracked run, the in-memory ones for an untracked run.
     *
     * @return array{0: array<int, SolarisBatchResult|CollectedResult>, 1: bool}
     */
    private function summaryResults(InMemoryBatchSink $collector, ?SolarisBatchRun $run): array
    {
        $collected = $collector->results();

        return match (true) {
            $collected === [] => [[], false],
            // A failed table read falls back to the in-memory results.
            $run !== null => SummaryResults::fromTable($run->id, $collected),
            default => SummaryResults::fromMemory($collected),
        };
    }

    /**
     * Close out a run: log any failures and hook errors, resolve the custom
     * completion message, then run the completion handlers against a
     * path-agnostic summary.
     *
     * @param  array<int, FailedRecord>  $failures
     * @param  array<string, mixed>  $userInput
     * @param  array<int, class-string>  $completionHandlers
     * @param  array<int, HookError>  $hookErrors
     * @param  array<int, SolarisBatchResult|CollectedResult>  $results
     * @param  class-string<CompletionMessage>|Closure|null  $completionMessage
     * @param  array<string, mixed>  $runData
     */
    public function finalize(
        string $actionName,
        int $succeeded,
        array $failures,
        int $discarded,
        array $userInput,
        ?SolarisBatchRun $run,
        array $completionHandlers,
        array $hookErrors = [],
        array $results = [],
        bool $resultsTruncated = false,
        string|Closure|null $completionMessage = null,
        bool $nothingFound = false,
        array $runData = [],
    ): BatchSummary {
        if ($failures !== [] || $hookErrors !== []) {
            $this->reportFailures($actionName, $failures, $hookErrors);
        }

        $summary = new BatchSummary(
            actionName: $actionName,
            runId: $run?->id,
            succeeded: $succeeded,
            failed: count($failures),
            discarded: $discarded,
            status: $run === null ? BatchRunStatus::Completed : $run->status,
            queued: false,
            userInput: UserInputUploads::forStorage($userInput), // the summary has to serialise
            hookErrors: count($hookErrors),
            results: $results,
            resultsTruncated: $resultsTruncated,
            nothingFound: $nothingFound,
            runData: $runData,
        );

        $summary = CompletionMessageResolver::apply($completionMessage, $summary);

        (new CompletionHandlerRunner)->run($completionHandlers, $summary);

        return $summary;
    }

    /**
     * Log the failure manifest so failures (and hook errors) are never silently
     * dropped, regardless of which completion handlers are registered. Models are
     * reduced to their key to keep the log readable.
     *
     * @param  array<int, FailedRecord>  $failures
     * @param  array<int, HookError>  $hookErrors
     */
    private function reportFailures(string $actionName, array $failures, array $hookErrors): void
    {
        $describe = fn (FailedRecord|HookError $problem): array => [
            'identifier' => $problem->identifier,
            'reason' => $problem->reason,
            'input' => $problem->input instanceof Model ? $problem->input->getKey() : $problem->input,
        ];

        $parts = [];
        $context = [
            'action' => $actionName,
            'failures' => array_map($describe, $failures),
        ];

        if ($failures !== []) {
            $parts[] = count($failures).' record(s) failed';
        }

        if ($hookErrors !== []) {
            $parts[] = count($hookErrors).' write hook error(s)';
            $context['hook_errors'] = array_map($describe, $hookErrors);
        }

        $message = 'AiGenerateAction: '.implode(', ', $parts).' during a batched run.';

        $this->logToFailureChannel($message, $context);
    }

    /**
     * Log a batch diagnostic on the failure-logging channel (gated by
     * `failure_logging.enabled`). Used for the aggregated manifest and for
     * reconcile anomalies (unmatched / duplicate identifiers) — none of which
     * are bugs, so they go here rather than to `report()`.
     *
     * @param  array<string, mixed>  $context
     */
    private function logToFailureChannel(string $message, array $context = []): void
    {
        $config = FilamentSolaris::config();

        if (! $config->isFailureLoggingEnabled()) {
            return;
        }

        $channel = $config->getFailureLoggingChannel();

        if ($channel !== null) {
            Log::channel($channel)->warning($message, $context);

            return;
        }

        Log::warning($message, $context);
    }
}
