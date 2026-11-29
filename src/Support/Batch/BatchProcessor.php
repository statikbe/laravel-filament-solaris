<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Execution-agnostic records-loop engine: chunk source rows, get the AI's
 * structured response per chunk, reconcile output to input by identifier, write
 * the matches through a {@see RowTerminal} (collecting what each write produced
 * for the per-row and per-chunk hooks), and emit one BatchOutcome per batch to
 * the sink. No logging, no config, no Livewire — pure enough to unit-test with
 * plain arrays.
 */
final class BatchProcessor
{
    /**
     * @param  Closure(array<int, array<string, mixed>|Model>): BatchResponse  $generateResponse  real or faked; throws BatchGenerationException on an AI-call failure
     */
    public function __construct(
        private string $identifierKey,
        private Closure $generateResponse,
        private RowTerminal $terminal,
        private BatchSink $sink,
    ) {}

    /**
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     */
    public function process(iterable $rows, int $batchSize): void
    {
        foreach ($this->chunk($rows, $batchSize) as $batch) {
            try {
                $outcome = $this->reconcile($batch, ($this->generateResponse)($batch));
            } catch (BatchGenerationException $e) {
                $outcome = new BatchOutcome(0, $this->markFailed($batch, $e->getMessage()), []);
            }

            $this->sink->record($outcome);
        }
    }

    /**
     * @param  array<int, array<string, mixed>|Model>  $batch
     */
    public function reconcile(array $batch, BatchResponse $response): BatchOutcome
    {
        $identifierKey = $this->identifierKey;

        $lookup = [];
        foreach ($batch as $index => $row) {
            $lookup[(string) $this->identifierFor($index, $row)] = $row;
        }

        $discarded = [];
        $consumed = [];
        $matched = [];

        foreach ($response->records as $outputRecord) {
            $id = $outputRecord[$identifierKey] ?? null;
            $key = $id === null ? null : (string) $id;

            if ($key !== null && isset($consumed[$key])) {
                $discarded[] = new DiscardedOutput('duplicate', $outputRecord, 'AiGenerateAction: duplicate identifier in records output, ignoring the repeat: '.json_encode($outputRecord));

                continue;
            }

            if ($key === null || ! isset($lookup[$key])) {
                $discarded[] = new DiscardedOutput('unmatched', $outputRecord, 'AiGenerateAction: unmatched or missing identifier in records output: '.json_encode($outputRecord));

                continue;
            }

            $row = $lookup[$key];
            unset($lookup[$key]);
            $consumed[$key] = true;

            $attrs = $outputRecord;
            unset($attrs[$identifierKey]);

            $matched[] = [$id, $row, $attrs, $row];
        }

        [$succeeded, $failures, $hookErrors] = $this->writeRows($matched);

        foreach ($response->failed as $failure) {
            $id = $failure->identifier;
            $input = null;
            if ($id !== null && isset($lookup[(string) $id])) {
                $input = $lookup[(string) $id];
                unset($lookup[(string) $id]);
            }
            $failures[] = new FailedRecord(identifier: $id, reason: $failure->reason, input: $input);
        }

        foreach ($lookup as $id => $row) {
            $failures[] = new FailedRecord(identifier: $id, reason: 'no response from AI', input: $row);
        }

        return new BatchOutcome($succeeded, $failures, $discarded, $hookErrors);
    }

    /**
     * From-scratch path (no input rows to reconcile against): write every
     * returned record with a null input, run the hooks, and carry the AI's
     * `failed[]` over. The caller records the returned outcome to its sink.
     */
    public function writeAll(BatchResponse $response): BatchOutcome
    {
        $rows = [];
        foreach ($response->records as $index => $record) {
            $attrs = $record;
            unset($attrs[$this->identifierKey]);

            $rows[] = [$record[$this->identifierKey] ?? $index, null, $attrs, $record];
        }

        [$succeeded, $writeFailures, $hookErrors] = $this->writeRows($rows);

        return new BatchOutcome($succeeded, [...$response->failed, ...$writeFailures], [], $hookErrors);
    }

    /**
     * Write each row through the terminal, collect what it produced, and run the
     * hooks: afterRow() after each successful write, afterChunk() once with every
     * produced value when at least one row was written. A write that throws is a
     * FailedRecord; a hook that throws is report()ed and becomes a HookError —
     * one per written row for a chunk hook — and never changes `succeeded`.
     *
     * @param  array<int, array{0: mixed, 1: array<string, mixed>|Model|null, 2: array<string, mixed>, 3: mixed}>  $rows  [identifier, input, attrs, failure input]
     * @return array{0: int, 1: array<int, FailedRecord>, 2: array<int, HookError>}
     */
    private function writeRows(array $rows): array
    {
        $failures = [];
        $hookErrors = [];
        $written = [];

        foreach ($rows as [$identifier, $input, $attrs, $failureInput]) {
            try {
                $produced = $this->terminal->writeRow($identifier, $input, $attrs);
            } catch (\Throwable $e) {
                $failures[] = new FailedRecord(identifier: $identifier, reason: 'write error: '.$e->getMessage(), input: $failureInput);

                continue;
            }

            $written[] = [$identifier, $input, $produced];

            try {
                $this->terminal->afterRow($produced);
            } catch (\Throwable $e) {
                report($e);
                $hookErrors[] = new HookError($identifier, 'row hook error: '.$e->getMessage(), $input);
            }
        }

        if ($written !== []) {
            try {
                $this->terminal->afterChunk(array_column($written, 2));
            } catch (\Throwable $e) {
                report($e);
                foreach ($written as [$identifier, $input]) {
                    $hookErrors[] = new HookError($identifier, 'chunk hook error: '.$e->getMessage(), $input);
                }
            }
        }

        return [count($written), $failures, $hookErrors];
    }

    /**
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @return array<int, FailedRecord>
     */
    private function markFailed(array $batch, string $reason): array
    {
        $failures = [];
        foreach ($batch as $index => $row) {
            $failures[] = new FailedRecord(identifier: $this->identifierFor($index, $row), reason: $reason, input: $row);
        }

        return $failures;
    }

    /**
     * Resolve a batch row's identifier: its position when keyed by `_index`,
     * otherwise the model key for Eloquent models, or the keyed array value
     * for plain-array descriptors (worker path).
     *
     * @param  array<string, mixed>|Model  $row
     */
    private function identifierFor(int $index, array|Model $row): mixed
    {
        if ($this->identifierKey === '_index') {
            return $index;
        }

        return $row instanceof Model
            ? $row->getKey()
            : ($row[$this->identifierKey] ?? null);
    }

    /**
     * Chunk rows into batchSize-sized slices. Delegates to the public static
     * `chunkRows()` so external callers (e.g. QueuedRunner) can chunk identically.
     *
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     * @return iterable<int, array<int, array<string, mixed>|Model>>
     */
    private function chunk(iterable $rows, int $batchSize): iterable
    {
        return self::chunkRows($rows, $batchSize);
    }

    /**
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     * @return iterable<int, array<int, array<string, mixed>|Model>>
     */
    public static function chunkRows(iterable $rows, int $batchSize): iterable
    {
        if ($rows instanceof Collection || $rows instanceof EloquentCollection) {
            foreach ($rows->chunk($batchSize) as $chunk) {
                yield array_values($chunk->all());
            }

            return;
        }

        $rowsArray = is_array($rows) ? $rows : iterator_to_array($rows);
        foreach (array_chunk($rowsArray, $batchSize) as $chunk) {
            yield $chunk;
        }
    }
}
