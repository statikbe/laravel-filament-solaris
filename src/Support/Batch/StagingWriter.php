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
 * `source` is the input row: a plain array as given; for a model, the
 * attributes the prompt showed the AI ({@see BatchPromptBuilder::contextForRow()})
 * plus `_model` (its morph class) and `_key`, so the review can show it and a
 * commit can re-fetch each model, whatever its class. `proposed` is the
 * sanitized output, narrowed to the response schema's fields — what an approve writes.
 *
 * @internal
 */
final class StagingWriter implements BatchSink, RowTerminal
{
    private BatchPromptBuilder $context;

    private int $nextFreePosition;

    /**
     * @param  array<string, int>|null  $positionsByKey  batched update: primary key => run-wide position; null when identifiers are positions
     * @param  int  $rowCount  number of source rows; failures without a position are placed from here on
     * @param  array<int, string>  $contextColumns  the run's prompt context columns
     * @param  array<int, string>|null  $columns  the response schema's fields: anything else the AI returns is dropped; null keeps every field
     */
    public function __construct(
        private SolarisBatchRun $run,
        private ?SanitizerExecutor $sanitizers = null,
        private ?array $positionsByKey = null,
        int $rowCount = 0,
        array $contextColumns = [],
        private ?array $columns = null,
    ) {
        $this->context = new BatchPromptBuilder('_index', $contextColumns);
        $this->nextFreePosition = $rowCount;
    }

    /**
     * @param  array<string, mixed>|Model|null  $input
     * @param  array<string, mixed>  $attrs
     * @param  array<int, File>  $attachments  not staged: a commit resolves the row's files again
     */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = []): SolarisStagedRecord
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
            );
        }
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
     * The input row as stored in `source`: an array as is, a model as the
     * attributes the prompt showed plus `_model` (morph class) and `_key`,
     * null on the from-scratch path.
     *
     * @param  array<string, mixed>|Model|null  $input
     * @return array<string, mixed>|null
     */
    public function describeSource(array|Model|null $input): ?array
    {
        if ($input instanceof Model) {
            return [...$this->context->contextForRow($input), '_model' => $input->getMorphClass(), '_key' => $input->getKey()];
        }

        return $input;
    }

    /**
     * The model a stored `source` stands for — [morph class, key] — or null for
     * an array or from-scratch row ({@see describeSource()}).
     *
     * @param  array<string, mixed>|null  $source
     * @return array{0: string, 1: int|string}|null
     */
    public static function sourceIdentity(?array $source): ?array
    {
        $class = $source['_model'] ?? null;
        $key = $source['_key'] ?? null;

        return is_string($class) && (is_int($key) || is_string($key)) ? [$class, $key] : null;
    }

    /**
     * @param  array<string, mixed>|Model|null  $input
     * @param  array<string, mixed>|null  $proposed
     */
    private function stage(int $position, array|Model|null $input, ?array $proposed, StagedRecordStatus $status, ?string $reason): SolarisStagedRecord
    {
        $this->nextFreePosition = max($this->nextFreePosition, $position + 1);

        return $this->run->stagedRecords()->create([
            'position' => $position,
            'source' => $this->describeSource($input),
            'proposed' => $proposed,
            'status' => $status,
            'reason' => $reason,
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
