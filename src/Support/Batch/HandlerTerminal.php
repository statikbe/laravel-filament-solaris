<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Enumerable;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\RejectsRow;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;
use Throwable;

/**
 * Terminal for a {@see Handle} destination: turns each reconciled row into a
 * {@see RowResult} and hands it to the user's handler, per row (in writeRow) or
 * per chunk (in commitChunk). Class handlers are resolved from the container
 * once per terminal instance. A failed call is retried per the Handle's
 * tries / backoff / retryWhen (spec 55); a call that finally fails is
 * report()ed once (spec 57) before the processor fails the row / chunk.
 *
 * @internal
 */
class HandlerTerminal implements CollectingTerminal, RowTerminal
{
    private ?object $resolved = null;

    /** @var array<string, mixed> per-row handler returns of the current chunk, by RowResult key (collection on only) */
    private array $rowReturns = [];

    /** The per-chunk handler's return for the current chunk (collection on only). */
    private mixed $chunkReturn = null;

    private ?RetryPolicy $retryPolicy = null;

    /**
     * @param  string  $keyPrefix  the run id, or a per-run UUID when the run is untracked
     * @param  array<string, mixed>  $userInput
     * @param  array<string, mixed>  $runData
     */
    public function __construct(
        private Handle $handle,
        private string $keyPrefix,
        private ?string $runId,
        private array $userInput,
        private ?SanitizerExecutor $sanitizers = null,
        private array $runData = [],
    ) {}

    /**
     * @param  array<string, mixed>|Model|null  $input
     * @param  array<string, mixed>  $attrs
     * @param  array<int, File>  $attachments
     * @param  array<string, array<string, mixed>>  $metadata
     */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = [], array $metadata = []): RowResult
    {
        $row = new RowResult(
            output: $this->sanitizers?->execute($attrs) ?? $attrs,
            source: $input,
            attachments: $attachments,
            index: (int) $identifier,
            key: $this->keyPrefix.':'.$identifier,
            runId: $this->runId,
            userInput: $this->userInput,
            metadata: $metadata,
            runData: $this->runData,
        );

        if (! $this->handle->isPerChunk()) {
            $returned = $this->call($row);

            if ($this->handle->collectsResults()) {
                $this->rowReturns[$row->key] = $returned;
            }
        }

        return $row;
    }

    /** @param  array<int, RowResult>  $produced */
    public function commitChunk(array $produced): void
    {
        $this->chunkReturn = null;

        if ($this->handle->isPerChunk()) {
            $returned = $this->call($produced);

            if ($this->handle->collectsResults()) {
                $this->chunkReturn = $returned;
            }
        }
    }

    /**
     * One result per committed row: a per-row handler's return, or the
     * per-chunk handler's return spread over the chunk's rows
     * ({@see spreadChunkReturn()}).
     *
     * @param  array<int, array{0: int, 1: mixed}>  $rows
     * @return array<int, CollectedResult>
     */
    public function collectedResults(array $rows): array
    {
        if (! $this->handle->collectsResults()) {
            return [];
        }

        /** @var array<int, RowResult> $produced */
        $produced = array_column($rows, 1);

        if ($this->handle->isPerChunk()) {
            $returns = $this->spreadChunkReturn($produced, $this->chunkReturn);
        } else {
            $returns = array_map(fn (RowResult $row): mixed => $this->rowReturns[$row->key] ?? null, $produced);
        }

        $this->rowReturns = [];
        $this->chunkReturn = null;

        $results = [];
        foreach ($rows as $position => [$index]) {
            $results[] = ResultValue::fromReturn($index, $produced[$position]->key, $returns[$position]);
        }

        return $results;
    }

    public function afterRow(mixed $produced): void {}

    public function afterChunk(array $produced): void {}

    public function failurePrefix(): string
    {
        return 'handler error: ';
    }

    public function usesRunWideIdentifiers(): bool
    {
        return true;
    }

    /**
     * Line a per-chunk handler's return up with the chunk's rows (spec 56): a
     * list with exactly one item per row is matched by position; otherwise an
     * array keyed only by the rows' `index` (or only by their `key`) — a short
     * list whose keys are row indexes included — is matched per row, a row whose
     * key is missing getting an empty result. Anything else — a scalar, a list
     * whose keys aren't all row indexes, unknown keys — goes whole onto the
     * first row and the other rows get empty results. An empty result is a
     * null return (no value, no subject). A returned Collection (any
     * {@see Enumerable}) is treated as its array; a bare Arrayable is not.
     *
     * @param  array<int, RowResult>  $rows
     * @return array<int, mixed> one return per row, by position
     */
    private function spreadChunkReturn(array $rows, mixed $returned): array
    {
        if ($returned instanceof Enumerable) {
            $returned = $returned->all();
        }

        if (is_array($returned) && array_is_list($returned) && count($returned) === count($rows)) {
            return $returned;
        }

        // Before the fallback, so a short list whose keys are row indexes ([0 => 'a', 1 => 'b']) spreads by index.
        if (is_array($returned) && $returned !== []) {
            foreach (['index', 'key'] as $field) {
                $keys = array_map(fn (RowResult $row): string => (string) $row->{$field}, $rows);

                if (array_diff(array_map('strval', array_keys($returned)), $keys) === []) {
                    return array_map(
                        fn (RowResult $row): mixed => $returned[$row->{$field}] ?? null,
                        $rows,
                    );
                }
            }
        }

        return [$returned, ...array_fill(0, count($rows) - 1, null)];
    }

    /**
     * Call the handler, retried per the Handle's tries / backoff / retryWhen
     * (spec 55) — with the same payload on every attempt, so a RowResult's key
     * stays stable. Once the tries are used up, the last error is report()ed —
     * once per failed invocation, so a retry that succeeds reports nothing —
     * and propagates (the processor fails the row / chunk with it, spec 57).
     * A {@see JobInterruptedException} is never reported, nor is a deliberate
     * {@see RejectsRow} rejection, which is never retried either (spec 62).
     *
     * Returns what the successful attempt returned.
     *
     * @param  RowResult|array<int, RowResult>  $payload
     */
    private function call(RowResult|array $payload): mixed
    {
        $handler = $this->handle->getHandler();

        try {
            return $this->retryPolicy()->run(function () use ($handler, $payload): mixed {
                if ($handler instanceof Closure) {
                    return $handler($payload);
                }

                /** @var RowHandler|ChunkHandler $instance */
                $instance = $this->resolved ??= app($handler);

                return $instance->handle($payload);
            });
        } catch (Throwable $e) {
            if (! $e instanceof JobInterruptedException && ! $e instanceof RejectsRow) {
                report($e);
            }

            throw $e;
        }
    }

    private function retryPolicy(): RetryPolicy
    {
        return $this->retryPolicy ??= RetryPolicy::forHandlers(
            $this->handle->getTries(),
            $this->handle->getBackoff(),
            $this->handle->getRetryWhen(),
            FilamentSolaris::config()->getRetryMaxWaitSeconds(),
        );
    }
}
