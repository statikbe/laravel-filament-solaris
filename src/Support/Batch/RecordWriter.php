<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Files\File;
use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;

/**
 * Filament-free record write-back for the records loop: creates a new model on
 * the create terminal, or updates the matched model on the update terminal —
 * either the live Eloquent instance (inline path) or a re-fetched model keyed by
 * its primary key (queued worker path, where the descriptor is a plain array).
 *
 * Reused by the inline batch path and the queued worker. Also runs the
 * destination's afterWritten / afterChunkWritten hooks (a Closure, or a class
 * resolved from the container); the BatchProcessor turns their throws into
 * hook errors.
 */
class RecordWriter implements CollectingTerminal, RowTerminal
{
    public const CREATE = 'create';

    public const UPDATE = 'update';

    /**
     * @param  class-string<Model>  $modelClass
     * @param  self::CREATE|self::UPDATE  $terminal
     * @param  class-string<AfterWritten>|Closure(WrittenRecord): void|null  $afterWritten
     * @param  class-string<AfterChunkWritten>|Closure(array<int, WrittenRecord>): void|null  $afterChunkWritten
     * @param  bool  $collectResults  collect one result per written row, its subject the written model (spec 56)
     * @param  string  $resultKeyPrefix  a collected result's key is "{prefix}:{index}": the run id, or a per-run UUID when untracked
     * @param  array<string, mixed>  $runData  handed on to the write hooks, never written
     */
    public function __construct(
        private string $modelClass,
        private string $terminal,
        private ?SanitizerExecutor $sanitizers = null,
        private string|Closure|null $afterWritten = null,
        private string|Closure|null $afterChunkWritten = null,
        private bool $collectResults = false,
        private string $resultKeyPrefix = '',
        private array $runData = [],
    ) {}

    /**
     * A copy that hands `$runData` on to the write hooks.
     *
     * @param  array<string, mixed>  $runData
     */
    public function withRunData(array $runData): static
    {
        $writer = clone $this;
        $writer->runData = $runData;

        return $writer;
    }

    /**
     * @param  array<string, mixed>|Model|null  $input
     * @param  array<string, mixed>  $attrs
     * @param  array<int, File>  $attachments  ignored: write-back has nowhere to put files
     * @param  array<string, array<string, mixed>>  $metadata  handed on to the afterWritten hooks, never written
     */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = [], array $metadata = []): WrittenRecord
    {
        // The create terminal ignores the row, so the from-scratch path's null input is safe.
        return new WrittenRecord($identifier, $this->write($input ?? [], $attrs), $input, $metadata, $this->runData);
    }

    /** @param  WrittenRecord  $produced */
    public function afterRow(mixed $produced): void
    {
        if ($this->afterWritten instanceof Closure) {
            ($this->afterWritten)($produced);
        } elseif ($this->afterWritten !== null) {
            app($this->afterWritten)->handle($produced);
        }
    }

    /** Rows are persisted one by one in writeRow(); nothing to commit per chunk. */
    public function commitChunk(array $produced): void {}

    public function failurePrefix(): string
    {
        return 'write error: ';
    }

    public function usesRunWideIdentifiers(): bool
    {
        return false;
    }

    /** @param  array<int, WrittenRecord>  $produced */
    public function afterChunk(array $produced): void
    {
        if ($this->afterChunkWritten instanceof Closure) {
            ($this->afterChunkWritten)($produced);
        } elseif ($this->afterChunkWritten !== null) {
            app($this->afterChunkWritten)->handle($produced);
        }
    }

    /**
     * One result per written row, linked to the written model; [] when
     * collection is off.
     *
     * @param  array<int, array{0: int, 1: mixed}>  $rows
     * @return array<int, CollectedResult>
     */
    public function collectedResults(array $rows): array
    {
        if (! $this->collectResults) {
            return [];
        }

        $results = [];
        foreach ($rows as [$index, $written]) {
            /** @var WrittenRecord $written */
            $results[] = ResultValue::fromModel($index, $this->resultKeyPrefix.':'.$index, $written->model);
        }

        return $results;
    }

    /**
     * Create or update the record and return the written model: the created
     * model, the live model that was updated, or (worker path) the re-fetched one.
     *
     * @param  array<string, mixed>|Model  $row
     * @param  array<string, mixed>  $attrs
     */
    public function write(array|Model $row, array $attrs): Model
    {
        $attrs = $this->sanitizers?->execute($attrs) ?? $attrs;

        if ($this->terminal === self::CREATE) {
            return $this->modelClass::create($attrs);
        }

        // UPDATE
        if ($row instanceof Model) {
            $row->update($attrs);

            return $row;
        }

        // Worker path: descriptor is a plain array carrying the pk. Re-fetch fresh so we
        // write to current DB state; a row deleted mid-run becomes a recorded failure.
        $key = $row[(new ($this->modelClass)())->getKeyName()] ?? null;
        $model = $key === null ? null : $this->modelClass::find($key);

        if ($model === null) {
            throw new RuntimeException('updateRecords target no longer exists for identifier '.json_encode($key));
        }

        $model->update($attrs);

        return $model;
    }
}
