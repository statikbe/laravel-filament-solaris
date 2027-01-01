<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;

/**
 * The terminal and sink of a staged run (spec 59): instead of writing to the
 * destination, every reconciled row becomes a `ready` {@see SolarisStagedRecord}
 * of the run, and every failure the {@see BatchProcessor} records — AI
 * `failed[]`, rows the AI skipped, a failed chunk or per-row call — becomes a
 * `failed` one with its reason. Rows go in through {@see writeRow()} (as the
 * terminal); failures arrive in the chunk's {@see BatchOutcome} (as the sink).
 *
 * A staged row's `position` is the source row's run-wide index, unique per
 * run. The processor hands rows over as run-wide positions, except for a
 * batched update, whose identifiers are primary keys: those are mapped back
 * with `$positionsByKey`. A failure without an input row — a from-scratch
 * `failed[]` entry, or an AI `failed[]` identifier that matches no row still
 * open in its chunk (made up, already written, or another chunk's) — is not a
 * source row, so it is placed after the run's rows rather than on top of one.
 *
 * `source` is the input row as the review shows it: a plain array as given,
 * or a model's attributes the prompt showed the AI
 * ({@see BatchPromptBuilder::contextForRow()}). A model row's identity — its
 * morph class and key — goes in the separate `source_type` / `source_key`
 * columns, set here only when the input really is a model, so a commit can
 * re-fetch it whatever its class; row data can never claim one (an array
 * row's own `_model` / `_key` keys are dropped). `proposed` is the
 * sanitized output, narrowed to the response schema's fields — what an approve writes.
 *
 * On the queue (spec 60) a worker sees row descriptors, not the rows: the
 * dispatcher describes each row up front ({@see stagedSource()}) and the job
 * hands this writer those descriptions by run-wide position
 * (`$stagedSources`). A row staged at such a position takes its source and
 * identity from there — never from the input it arrives with, which may be
 * an AI record — and any other row is described from its input as above.
 * Each job places its row-less failures after the highest position staged
 * when it started, so on a concurrent queue two jobs may give such failures
 * the same position (source rows never share one); readers of staged rows in
 * order sort by position, then id.
 *
 * @internal
 */
final class StagingWriter implements BatchSink, RowTerminal
{
    /** The key a queued staging row descriptor carries its {@see stagedSource()} under. */
    public const SOURCE = '_staged';

    private BatchPromptBuilder $context;

    private int $nextFreePosition;

    /**
     * @param  array<string, int>|null  $positionsByKey  batched update: primary key => run-wide position; null when identifiers are positions
     * @param  int  $rowCount  number of source rows; failures without a position are placed from here on
     * @param  array<int, string>  $contextColumns  the run's prompt context columns
     * @param  array<int, string>|null  $columns  the response schema's fields: anything else the AI returns is dropped; null keeps every field
     * @param  array<int, array{source: array<string, mixed>|null, type: string|null, key: string|null}>  $stagedSources  queued staging: run-wide position => the row as described at dispatch
     */
    public function __construct(
        private SolarisBatchRun $run,
        private ?SanitizerExecutor $sanitizers = null,
        private ?array $positionsByKey = null,
        int $rowCount = 0,
        array $contextColumns = [],
        private ?array $columns = null,
        private array $stagedSources = [],
    ) {
        $this->context = new BatchPromptBuilder('_index', $contextColumns);
        $this->nextFreePosition = $rowCount;
    }

    /**
     * @param  array<string, mixed>|Model|null  $input
     * @param  array<string, mixed>  $attrs
     * @param  array<int, File>  $attachments  not staged: a commit resolves the row's files again
     * @param  array<string, array<string, mixed>>  $metadata  stored on the row (spec 61); null when empty
     */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = [], array $metadata = []): SolarisStagedRecord
    {
        if ($this->columns !== null) {
            $attrs = array_intersect_key($attrs, array_flip($this->columns));
        }

        return $this->stage(
            $this->positionOf($identifier),
            $input,
            $this->sanitizers?->execute($attrs) ?? $attrs,
            StagedRecordStatus::Ready,
            null,
            metadata: $metadata === [] ? null : $metadata,
        );
    }

    /**
     * Stage the outcome's failures as `failed` rows; one without an input row goes
     * after the rows ({@see self}). Counts, discards and results are not kept.
     */
    public function record(BatchOutcome $outcome): void
    {
        foreach ($outcome->failures as $failure) {
            $this->stage(
                $failure->input === null ? $this->nextFreePosition() : $this->positionOf($failure->identifier),
                $failure->input,
                null,
                StagedRecordStatus::Failed,
                $failure->reason,
                $failure->isError,
            );
        }

        FailureReasons::record($this->run->id, $outcome->failures);
    }

    public function afterRow(mixed $produced): void {}

    public function commitChunk(array $produced): void {}

    public function afterChunk(array $produced): void {}

    public function failurePrefix(): string
    {
        return 'staging error: ';
    }

    /** Positions, except for a batched update: shifting its primary keys by the chunk offset would corrupt them. */
    public function usesRunWideIdentifiers(): bool
    {
        return $this->positionsByKey === null;
    }

    /**
     * The input row as stored in `source`: an array as given (without any
     * `_model` / `_key` keys, which once carried model identity, nor a
     * descriptor's {@see SOURCE}), a model as the attributes the prompt
     * showed, null on the from-scratch path.
     *
     * @param  array<string, mixed>|Model|null  $input
     * @return array<string, mixed>|null
     */
    public function describeSource(array|Model|null $input): ?array
    {
        if ($input instanceof Model) {
            return $this->context->contextForRow($input);
        }

        return $input === null ? null : array_diff_key($input, array_flip(['_model', '_key', self::SOURCE]));
    }

    /**
     * A source row described for a queued staging job (spec 60), at dispatch:
     * its `source` as {@see describeSource()} stores it, and — only for a
     * model — its morph class and key.
     *
     * @param  array<string, mixed>|Model  $row
     * @param  array<int, string>  $contextColumns  the run's prompt context columns
     * @return array{source: array<string, mixed>|null, type: string|null, key: string|null}
     */
    public static function stagedSource(array|Model $row, array $contextColumns): array
    {
        return [
            'source' => $row instanceof Model
                ? (new BatchPromptBuilder('_index', $contextColumns))->contextForRow($row)
                : array_diff_key($row, array_flip(['_model', '_key', self::SOURCE])),
            'type' => $row instanceof Model ? $row->getMorphClass() : null,
            'key' => $row instanceof Model ? (string) $row->getKey() : null,
        ];
    }

    /**
     * @param  array<string, mixed>|Model|null  $input
     * @param  array<string, mixed>|null  $proposed
     * @param  array<string, array<string, mixed>>|null  $metadata
     */
    private function stage(int $position, array|Model|null $input, ?array $proposed, StagedRecordStatus $status, ?string $reason, bool $isError = false, ?array $metadata = null): SolarisStagedRecord
    {
        $this->nextFreePosition = max($this->nextFreePosition, $position + 1);

        $described = $this->stagedSources[$position] ?? null;

        return $this->run->stagedRecords()->create([
            'position' => $position,
            'source' => $described === null ? $this->describeSource($input) : $described['source'],
            'source_type' => $described === null ? ($input instanceof Model ? $input->getMorphClass() : null) : $described['type'],
            'source_key' => $described === null ? ($input instanceof Model ? (string) $input->getKey() : null) : $described['key'],
            'proposed' => $proposed,
            'metadata' => $metadata,
            'status' => $status,
            'reason' => $reason,
            'is_error' => $isError,
        ]);
    }

    private function positionOf(mixed $identifier): int
    {
        if ($this->positionsByKey !== null) {
            return $identifier !== null && is_scalar($identifier) && isset($this->positionsByKey[(string) $identifier])
                ? $this->positionsByKey[(string) $identifier]
                : $this->nextFreePosition();
        }

        return is_numeric($identifier) && (int) $identifier >= 0 ? (int) $identifier : $this->nextFreePosition();
    }

    private function nextFreePosition(): int
    {
        return $this->nextFreePosition++;
    }
}
