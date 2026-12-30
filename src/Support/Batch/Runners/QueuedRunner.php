<?php

namespace Statikbe\FilamentSolaris\Support\Batch\Runners;

use Closure;
use Illuminate\Bus\Batch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Statikbe\FilamentSolaris\Jobs\CommitStagedChunkJob;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\BatchSink;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;

/**
 * Transport layer for a queued run: turn the action's pre-built plan into a
 * Bus::batch of ProcessChunkJob, with FinalizeRun as the ->finally hook. Owns all
 * Bus mechanics; knows nothing about prompt rendering or descriptor shape — those
 * arrive as closures (chunked) or a ready string (single-call) the action supplies.
 */
final class QueuedRunner
{
    /**
     * Chunked records-loop run: one job per chunk, prompts + descriptors rendered
     * lazily via the supplied closures. Each job carries its chunk offset (the
     * number of rows before it) so run-wide row indexes stay continuous.
     *
     * With a `$precheck` (the context-column guard, spec 62) a row it fails is
     * left out of its chunk's prompt — the others keep their chunk positions as
     * keys, so their `_index` stays theirs — and handed to the job as skipped,
     * which fails it without sending it. A chunk with every row skipped gets no
     * prompt and its job makes no AI call.
     *
     * @param  iterable<int, array<int, mixed>>  $chunks
     * @param  Closure(array<int, mixed>): string  $renderPrompt
     * @param  Closure(array<int, mixed>): array<int, array<string, mixed>>  $buildDescriptors
     * @param  array<int, array<string, mixed>>  $attachments
     * @param  (Closure(mixed, int): ?string)|null  $precheck  a reason to fail a row before its AI call, or null to send it
     */
    public function dispatch(
        SolarisBatchRun $run,
        BatchRunConfig $config,
        iterable $chunks,
        Closure $renderPrompt,
        Closure $buildDescriptors,
        array $attachments = [],
        ?Closure $precheck = null,
    ): void {
        $jobs = [];
        $offset = 0;

        foreach ($chunks as $chunk) {
            $chunk = array_values($chunk);
            $skipped = [];

            if ($precheck !== null) {
                foreach ($chunk as $position => $row) {
                    if (($reason = $precheck($row, $position)) !== null) {
                        $skipped[$position] = $reason;
                    }
                }
            }

            $sent = array_diff_key($chunk, $skipped);

            $jobs[] = new ProcessChunkJob(
                config: $config,
                prompt: $sent === [] ? '' : $renderPrompt($sent),
                rowDescriptors: array_values($buildDescriptors($chunk)),
                attachments: $attachments,
                chunkOffset: $offset,
                skippedRows: $skipped,
            );

            $offset += count($chunk);
        }

        // An empty source: no job would ever finalise the run. A lazy source only shows its size here.
        if ($jobs === []) {
            $run->update(['total' => 0]);
            (new FinalizeRun($run->id, $config->actionName))->handle();
            $run->refresh();

            return;
        }

        $this->dispatchBatch($run, $config, $jobs);
    }

    /**
     * One call per row (spec 53): one job per row, its offset = the row's run-wide
     * position. Rows are prepared one by one; a row whose files cannot be resolved
     * or serialised is not dispatched but recorded on the run as a failed row
     * (`attachments error: …`). When no row is left to dispatch, the run is
     * finalised right away, as {@see FinalizeRun} would after the last job, and
     * `$run` is refreshed so the caller sees it completed.
     *
     * Prompts and descriptors arrive pre-rendered (the caller renders them
     * before creating the run, so a throwing prompt leaves no run behind).
     * A row that carries a skip reason (the context-column guard, spec 62) is
     * not dispatched either: it is recorded as failed with that reason, its
     * files never resolved.
     *
     * @param  array<int, array{0: array<string, mixed>|Model, 1: string, 2: array<string, mixed>, 3?: ?string}>  $rows  [row, prompt, descriptor, skip reason] in source order
     * @param  Closure(array<string, mixed>|Model): array<int, array<string, mixed>>  $serializeRowFiles  may throw
     * @param  array<int, array<string, mixed>>  $attachments  run-level files, sent with every call
     * @param  BatchSink|null  $failureSink  where such a row's failure goes: the run's counts and problems by default; a queued staging run stages it
     */
    public function dispatchEach(
        SolarisBatchRun $run,
        BatchRunConfig $config,
        array $rows,
        Closure $serializeRowFiles,
        array $attachments = [],
        ?BatchSink $failureSink = null,
    ): void {
        $sink = $failureSink ?? new DatabaseBatchSink($run->id);
        $jobs = [];

        foreach (array_values($rows) as $offset => $prepared) {
            [$row, $prompt, $descriptor] = $prepared;

            if (($prepared[3] ?? null) !== null) {
                $sink->record(new BatchOutcome(0, [new FailedRecord($offset, $prepared[3], $row)]));

                continue;
            }

            try {
                $rowAttachments = $serializeRowFiles($row);
            } catch (\Throwable $e) {
                $sink->record(new BatchOutcome(0, [new FailedRecord($offset, 'attachments error: '.$e->getMessage(), $row, isError: true)]));

                continue;
            }

            $jobs[] = new ProcessChunkJob(
                config: $config,
                prompt: $prompt,
                rowDescriptors: [$descriptor],
                attachments: $attachments,
                chunkOffset: $offset,
                rowAttachments: $rowAttachments,
            );
        }

        if ($jobs === []) {
            (new FinalizeRun($run->id, $config->actionName))->handle();
            $run->refresh();

            return;
        }

        $this->dispatchBatch($run, $config, $jobs);
    }

    /**
     * Single-call / from-scratch run: exactly one job, no descriptors, a ready
     * prompt string (e.g. "extract products from the attached PDF").
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public function dispatchSingleCall(
        SolarisBatchRun $run,
        BatchRunConfig $config,
        string $prompt,
        array $attachments = [],
    ): void {
        $this->dispatchBatch($run, $config, [
            new ProcessChunkJob(config: $config, prompt: $prompt, rowDescriptors: [], attachments: $attachments),
        ]);
    }

    /**
     * The queued approve of a queued-staged run (spec 60): its commit jobs in one
     * batch on the run's queue and connection, never throttled (they make no AI
     * call), with FinalizeRun as the ->finally hook. With no job (every row
     * excluded) the run is finalised right away and `$run` refreshed.
     *
     * @param  array<int, CommitStagedChunkJob>  $jobs
     */
    public function dispatchCommit(SolarisBatchRun $run, BatchRunConfig $config, array $jobs): void
    {
        if ($jobs === []) {
            (new FinalizeRun($run->id, $config->actionName))->handle();
            $run->refresh();

            return;
        }

        $this->batch($run->id, $config->actionName, $config->queue, $config->connection, $jobs);
    }

    /**
     * Longest initial delay given to a throttled job. Amazon SQS rejects a
     * DelaySeconds above 900, so the spread stops at 15 minutes; the RateLimited
     * middleware paces the rest of a large run.
     */
    private const MAX_INITIAL_DELAY_MINUTES = 15;

    /**
     * A throttled run's jobs are spread over minutes at dispatch (job i waits
     * i / perMinute minutes, at most MAX_INITIAL_DELAY_MINUTES), so they do not all
     * hit the limiter and churn through releases at once. The sync queue ignores
     * the delay.
     *
     * @param  array<int, ProcessChunkJob>  $jobs
     */
    private function dispatchBatch(SolarisBatchRun $run, BatchRunConfig $config, array $jobs): void
    {
        $perMinute = $config->throttlePerMinute;

        foreach (array_values($jobs) as $position => $job) {
            $minutes = $perMinute === null
                ? 0
                : min(intdiv($position, $perMinute), self::MAX_INITIAL_DELAY_MINUTES);

            if ($minutes > 0) {
                $job->delay(now()->addMinutes($minutes));
            }
        }

        $this->batch($run->id, $config->actionName, $config->queue, $config->connection, $jobs);
    }

    /**
     * Dispatch the jobs as one Bus batch named after the run, each on the given
     * queue and connection, with FinalizeRun as the ->finally hook.
     *
     * @param  array<int, ProcessChunkJob|CommitStagedChunkJob>  $jobs
     */
    private function batch(string $runId, string $actionName, ?string $queue, ?string $connection, array $jobs): void
    {
        foreach ($jobs as $job) {
            if ($queue !== null) {
                $job->onQueue($queue);
            }

            if ($connection !== null) {
                $job->onConnection($connection);
            }
        }

        $pending = Bus::batch($jobs)
            ->name('solaris:'.$runId)
            ->allowFailures()
            ->finally(function (Batch $batch) use ($runId, $actionName, $queue, $connection) {
                $finalize = new FinalizeRun($runId, $actionName, $batch->cancelled(), $batch->hasFailures());

                if ($queue !== null) {
                    $finalize->onQueue($queue);
                }

                if ($connection !== null) {
                    $finalize->onConnection($connection);
                }

                dispatch($finalize);
            });

        if ($queue !== null) {
            $pending->onQueue($queue);
        }

        if ($connection !== null) {
            $pending->onConnection($connection);
        }

        $pending->dispatch();
    }
}
