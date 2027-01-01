<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Contracts\RejectsRow;
use Statikbe\FilamentSolaris\Enums\FailureReason;

/**
 * Execution-agnostic records-loop engine: chunk source rows, get the AI's
 * structured response per chunk, reconcile output to input by identifier, write
 * the matches through a {@see RowTerminal} (collecting what each write produced
 * for the per-row and per-chunk hooks), and emit one BatchOutcome per batch to
 * the sink. No logging, no config, no Livewire — pure enough to unit-test with
 * plain arrays.
 *
 * With field metadata on (spec 61) every returned record is opened by its
 * {@see FieldEnvelopes} first: the terminal gets the plain values and the
 * per-field metadata, and an incomplete record fails its row.
 */
final class BatchProcessor
{
    /**
     * @param  Closure(array<int, array<string, mixed>|Model>): BatchResponse  $generateResponse  real or faked; throws BatchGenerationException on an AI-call failure
     * @param  FieldEnvelopes|null  $envelopes  field metadata on: opens each returned record before it is written
     * @param  (Closure(array<string, mixed>|Model, int): ?string)|null  $precheck  a reason to fail a row before its AI call (the context-column guard, spec 62), or null to send it; gets the row and its position in its chunk (process()) or in the rows given (processEach())
     */
    public function __construct(
        private string $identifierKey,
        private Closure $generateResponse,
        private RowTerminal $terminal,
        private BatchSink $sink,
        private ?FieldEnvelopes $envelopes = null,
        private ?Closure $precheck = null,
    ) {}

    /**
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     * @param  int  $startOffset  run-wide position of the first row (queued chunks start mid-run)
     */
    public function process(iterable $rows, int $batchSize, int $startOffset = 0): void
    {
        $offset = $startOffset;

        foreach ($this->chunk($rows, $batchSize) as $batch) {
            $this->sink->record($this->processChunk($batch, $offset));
            $offset += count($batch);
        }
    }

    /**
     * One chunk: rows the precheck fails are failed first and left out of the
     * AI call; the rest keep their chunk positions as keys, so their identifiers
     * (and run-wide positions) are the ones they would have had. A chunk left
     * without rows makes no call.
     *
     * @param  array<int, array<string, mixed>|Model>  $batch
     */
    private function processChunk(array $batch, int $offset): BatchOutcome
    {
        $skipped = [];

        if ($this->precheck !== null) {
            foreach ($batch as $index => $row) {
                $reason = ($this->precheck)($row, $index);

                if ($reason !== null) {
                    $skipped[] = new FailedRecord(identifier: $this->runWideIdentifier($this->identifierFor($index, $row), $offset), reason: $reason, input: $row);
                    unset($batch[$index]);
                }
            }

            if ($batch === []) {
                return new BatchOutcome(0, $skipped);
            }
        }

        try {
            $outcome = $this->reconcile($batch, ($this->generateResponse)($batch), $offset);
        } catch (BatchGenerationException $e) {
            $outcome = new BatchOutcome(0, $this->markFailed($batch, $e, $offset));
        }

        if ($skipped === []) {
            return $outcome;
        }

        return new BatchOutcome($outcome->succeeded, [...$skipped, ...$outcome->failures], $outcome->discarded, $outcome->hookErrors, $outcome->results);
    }

    /**
     * One-call-per-row mode: resolve each row's own files, make one AI call for
     * the row, and write its response through the terminal as a one-row chunk.
     * Identifiers are always run-wide positions (`$startOffset + position`),
     * whatever the terminal's usesRunWideIdentifiers() says — there is no
     * chunk-local `_index` here. One BatchOutcome per row goes to the sink. A
     * row whose files or call fail becomes a FailedRecord (not report()ed) and
     * the run continues; an empty array response is a valid (empty) result, a
     * non-empty JSON list is not (no attribute object). A row the precheck
     * fails is failed before its prompt, files and call.
     *
     * The row's prompt is rendered by `$renderPrompt` OUTSIDE the guarded call:
     * a prompt closure/View that throws is a developer bug and propagates out
     * of the run (as the batched path's prompt build does) instead of becoming
     * a per-row `AI call error:`. Without `$renderPrompt` (the worker, whose
     * prompt is already rendered) `$callOne` gets a null prompt.
     *
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     * @param  Closure(array<string, mixed>|Model): array<int, File>  $resolveAttachments  the row's own files; throws on failure
     * @param  Closure(array<string, mixed>|Model, array<int, File>, ?string): mixed  $callOne  the parsed response object for the row; throws on failure
     * @param  int  $startOffset  run-wide position of the first row (queued chunks start mid-run)
     * @param  (Closure(array<string, mixed>|Model): string)|null  $renderPrompt  the row's prompt; a throw propagates
     */
    public function processEach(iterable $rows, Closure $resolveAttachments, Closure $callOne, int $startOffset = 0, ?Closure $renderPrompt = null): void
    {
        $identifier = $startOffset;

        foreach ($rows as $row) {
            $reason = $this->precheck === null ? null : ($this->precheck)($row, $identifier - $startOffset);

            if ($reason !== null) {
                $this->sink->record(new BatchOutcome(0, [new FailedRecord($identifier++, $reason, $row)]));

                continue;
            }

            $prompt = $renderPrompt === null ? null : $renderPrompt($row);

            $this->sink->record($this->processOne($identifier++, $row, $prompt, $resolveAttachments, $callOne));
        }
    }

    /**
     * @param  array<string, mixed>|Model  $row
     */
    private function processOne(int $identifier, array|Model $row, ?string $prompt, Closure $resolveAttachments, Closure $callOne): BatchOutcome
    {
        try {
            $files = $resolveAttachments($row);
        } catch (\Throwable $e) {
            return new BatchOutcome(0, [new FailedRecord($identifier, 'attachments error: '.$e->getMessage(), $row, isError: true)]);
        }

        try {
            $attrs = $callOne($row, $files, $prompt);
            if (! is_array($attrs)) {
                throw BatchGenerationException::because('expected a JSON object, got '.get_debug_type($attrs), FailureReason::Incomplete);
            }
            if ($attrs !== [] && array_is_list($attrs)) {
                throw BatchGenerationException::because('expected a JSON object, got a JSON list', FailureReason::Incomplete);
            }
        } catch (JobInterruptedException $e) {
            // Another instance of this job is already writing: fail the job as a whole,
            // so this row is never also counted as a per-row failure.
            throw $e;
        } catch (\Throwable $e) {
            return new BatchOutcome(0, [FailedRecord::fromAiError($identifier, 'AI call error: '.$e->getMessage(), $row, $e)]);
        }

        [$attrs, $metadata, $incomplete] = $this->open($attrs);

        if ($incomplete !== null) {
            return new BatchOutcome(0, [new FailedRecord($identifier, $incomplete, $row, kind: FailureReason::Incomplete)]);
        }

        [$succeeded, $failures, $hookErrors, $results] = $this->writeRows([[$identifier, $row, $attrs, $row, $identifier, $files, $metadata]]);

        return new BatchOutcome($succeeded, $failures, [], $hookErrors, $results);
    }

    /**
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @param  int  $offset  run-wide position of the batch's first row; only used when the terminal asks for run-wide identifiers
     */
    public function reconcile(array $batch, BatchResponse $response, int $offset = 0): BatchOutcome
    {
        $identifierKey = $this->identifierKey;

        $lookup = [];
        $positions = [];
        foreach ($batch as $index => $row) {
            $key = (string) $this->identifierFor($index, $row);
            $lookup[$key] = $row;
            $positions[$key] = $index;
        }

        $discarded = [];
        $consumed = [];
        $matched = [];
        $incomplete = [];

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

            [$attrs, $metadata, $reason] = $this->open($attrs);

            if ($reason !== null) {
                $incomplete[] = new FailedRecord(identifier: $this->runWideIdentifier($id, $offset), reason: $reason, input: $row, kind: FailureReason::Incomplete);

                continue;
            }

            // Element 4 is the row's run-wide position, for collected results — also
            // for write terminals, whose identifiers stay chunk-local.
            $matched[$positions[$key]] = [$this->runWideIdentifier($id, $offset), $row, $attrs, $row, $offset + $positions[$key], [], $metadata];
        }

        // Run-wide terminals (handlers) see rows in input order; write terminals keep
        // the AI response's order.
        if ($this->terminal->usesRunWideIdentifiers()) {
            ksort($matched);
        }
        $matched = array_values($matched);

        [$succeeded, $failures, $hookErrors, $results] = $this->writeRows($matched);
        $failures = [...$failures, ...$incomplete];

        foreach ($response->failed as $failure) {
            $id = $failure->identifier;
            $input = null;
            if ($id !== null && isset($lookup[(string) $id])) {
                $input = $lookup[(string) $id];
                unset($lookup[(string) $id]);
            }
            $failures[] = new FailedRecord(identifier: $this->runWideIdentifier($id, $offset), reason: $failure->reason, input: $input, kind: $failure->kind);
        }

        foreach ($lookup as $id => $row) {
            $failures[] = new FailedRecord(identifier: $this->runWideIdentifier($id, $offset), reason: 'no response from AI', input: $row, kind: FailureReason::Incomplete);
        }

        return new BatchOutcome($succeeded, $failures, $discarded, $hookErrors, $results);
    }

    /**
     * From-scratch path (no input rows to reconcile against): write every
     * returned record with a null input, run the hooks, and carry the AI's
     * `failed[]` over. The caller records the returned outcome to its sink.
     * A run-wide terminal gets each record's position in the response (there
     * is no input to echo); write terminals keep the echoed identifier. A
     * collected result's index is always the record's position in the response.
     */
    public function writeAll(BatchResponse $response): BatchOutcome
    {
        $positional = $this->terminal->usesRunWideIdentifiers();

        $rows = [];
        $incomplete = [];
        $position = 0;
        foreach ($response->records as $index => $record) {
            $attrs = $record;
            unset($attrs[$this->identifierKey]);

            $identifier = $positional ? $position : ($record[$this->identifierKey] ?? $index);
            [$attrs, $metadata, $reason] = $this->open($attrs);

            if ($reason !== null) {
                $incomplete[] = new FailedRecord($identifier, $reason, kind: FailureReason::Incomplete);
                $position++;

                continue;
            }

            $rows[] = [$identifier, null, $attrs, $record, $position++, [], $metadata];
        }

        [$succeeded, $writeFailures, $hookErrors, $results] = $this->writeRows($rows);

        return new BatchOutcome($succeeded, [...$response->failed, ...$incomplete, ...$writeFailures], [], $hookErrors, $results);
    }

    /**
     * Write rows that were reconciled earlier — a committed staged run (spec 59)
     * — through the terminal as one chunk, with the same hooks, commit, result
     * collection and failure capture as a live chunk. Each row carries its
     * identifier and run-wide position as decided by the caller; `$failures`
     * (rows that failed before this write) are carried into the outcome.
     *
     * @param  array<int, array{0: mixed, 1: array<string, mixed>|Model|null, 2: array<string, mixed>, 3: int, 4?: array<int, File>, 5?: array<string, array<string, mixed>>}>  $rows  [identifier, input, attrs, run-wide position, row files, per-field metadata]
     * @param  array<int, FailedRecord>  $failures
     */
    public function writeReconciled(array $rows, array $failures = []): BatchOutcome
    {
        [$succeeded, $writeFailures, $hookErrors, $results] = $this->writeRows(array_map(
            static fn (array $row): array => [$row[0], $row[1], $row[2], $row[1], $row[3], $row[4] ?? [], $row[5] ?? []],
            $rows,
        ));

        return new BatchOutcome($succeeded, [...$failures, ...$writeFailures], [], $hookErrors, $results);
    }

    /**
     * Write each row through the terminal, collect what it produced, and run the
     * follow-ups: afterRow() after each successful write, then — when at least
     * one row was written — commitChunk() and afterChunk() once with every
     * produced value. A write that throws is a FailedRecord; a commitChunk() that
     * throws fails every written row of the chunk (`succeeded` 0, afterChunk()
     * skipped); both reasons carry the terminal's failure prefix — except a
     * {@see RejectsRow}, whose message is the reason as written, not an error
     * (spec 62). The processor
     * does not report() these: a {@see HandlerTerminal} reports its handler's
     * final failure itself (spec 57), a {@see RecordWriter} write failure stays
     * unreported. A hook that throws is report()ed and becomes a HookError — one per
     * written row for a chunk hook — and never changes `succeeded`.
     *
     * Once the chunk is committed, a {@see CollectingTerminal} turns its written
     * rows into collected results (spec 56) — also when a hook failed; a failed
     * write or commit produces none. Collecting never fails a row: a throw is
     * report()ed and the chunk keeps no results.
     *
     * @param  array<int, array{0: mixed, 1: array<string, mixed>|Model|null, 2: array<string, mixed>, 3: mixed, 4: int, 5?: array<int, File>, 6?: array<string, array<string, mixed>>}>  $rows  [identifier, input, attrs, failure input, run-wide position, row files (one-call-per-row only), per-field metadata]
     * @return array{0: int, 1: array<int, FailedRecord>, 2: array<int, HookError>, 3: array<int, CollectedResult>}
     */
    private function writeRows(array $rows): array
    {
        $failures = [];
        $hookErrors = [];
        $written = [];

        foreach ($rows as $tuple) {
            [$identifier, $input, $attrs, $failureInput, $position] = $tuple;

            try {
                $produced = $this->terminal->writeRow($identifier, $input, $attrs, $tuple[5] ?? [], $tuple[6] ?? []);
            } catch (\Throwable $e) {
                $failures[] = $this->writeFailure($identifier, $e, $failureInput);

                continue;
            }

            $written[] = [$identifier, $input, $produced, $failureInput, $position];

            try {
                $this->terminal->afterRow($produced);
            } catch (\Throwable $e) {
                report($e);
                $hookErrors[] = new HookError($identifier, 'row hook error: '.$e->getMessage(), $input);
            }
        }

        if ($written === []) {
            return [0, $failures, $hookErrors, []];
        }

        $produced = array_column($written, 2);

        try {
            $this->terminal->commitChunk($produced);
        } catch (\Throwable $e) {
            foreach ($written as [$identifier, , , $failureInput]) {
                $failures[] = $this->writeFailure($identifier, $e, $failureInput);
            }

            return [0, $failures, $hookErrors, []];
        }

        $results = $this->collectResults($written);

        try {
            $this->terminal->afterChunk($produced);
        } catch (\Throwable $e) {
            report($e);
            foreach ($written as [$identifier, $input]) {
                $hookErrors[] = new HookError($identifier, 'chunk hook error: '.$e->getMessage(), $input);
            }
        }

        return [count($written), $failures, $hookErrors, $results];
    }

    /**
     * A row whose write (or chunk commit) threw: a {@see RejectsRow} fails it with
     * its message as written, not an error (spec 62); any other throwable with
     * the terminal's failure prefix, flagged as an error.
     */
    private function writeFailure(mixed $identifier, \Throwable $e, mixed $input): FailedRecord
    {
        if ($e instanceof RejectsRow) {
            return new FailedRecord(identifier: $identifier, reason: $e->getMessage(), input: $input, kind: FailureReason::Message);
        }

        return new FailedRecord(identifier: $identifier, reason: $this->terminal->failurePrefix().$e->getMessage(), input: $input, isError: true);
    }

    /**
     * A returned record (identifier removed) as [values, metadata, failure reason]:
     * opened by the envelopes with field metadata on, as is without.
     *
     * @param  array<string, mixed>  $attrs
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: ?string}
     */
    private function open(array $attrs): array
    {
        return $this->envelopes?->open($attrs) ?? [$attrs, [], null];
    }

    /**
     * @param  array<int, array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: int}>  $written
     * @return array<int, CollectedResult>
     */
    private function collectResults(array $written): array
    {
        if (! $this->terminal instanceof CollectingTerminal) {
            return [];
        }

        try {
            return $this->terminal->collectedResults(array_map(
                static fn (array $row): array => [$row[4], $row[2]],
                $written,
            ));
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @return array<int, FailedRecord>
     */
    private function markFailed(array $batch, BatchGenerationException $e, int $offset): array
    {
        $failures = [];
        foreach ($batch as $index => $row) {
            $failures[] = FailedRecord::fromAiError($this->runWideIdentifier($this->identifierFor($index, $row), $offset), $e->getMessage(), $row, $e);
        }

        return $failures;
    }

    /**
     * Shift a chunk-local `_index` identifier to its run-wide position when the
     * terminal asks for it. Write terminals, and null or non-numeric
     * identifiers (nothing to shift), pass through unchanged.
     */
    private function runWideIdentifier(mixed $identifier, int $offset): mixed
    {
        if (! $this->terminal->usesRunWideIdentifiers() || ! is_numeric($identifier)) {
            return $identifier;
        }

        return $offset + (int) $identifier;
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
