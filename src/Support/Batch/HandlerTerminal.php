<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;

/**
 * Terminal for a {@see Handle} destination: turns each reconciled row into a
 * {@see RowResult} and hands it to the user's handler, per row (in writeRow) or
 * per chunk (in commitChunk). Class handlers are resolved from the container
 * once per terminal instance.
 *
 * @internal
 */
class HandlerTerminal implements RowTerminal
{
    private ?object $resolved = null;

    /**
     * @param  string  $keyPrefix  the run id, or a per-run UUID when the run is untracked
     * @param  array<string, mixed>  $userInput
     */
    public function __construct(
        private Handle $handle,
        private string $keyPrefix,
        private ?string $runId,
        private array $userInput,
        private ?SanitizerExecutor $sanitizers = null,
    ) {}

    /**
     * @param  array<string, mixed>|Model|null  $input
     * @param  array<string, mixed>  $attrs
     * @param  array<int, File>  $attachments
     */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = []): RowResult
    {
        $row = new RowResult(
            output: $this->sanitizers?->execute($attrs) ?? $attrs,
            source: $input,
            attachments: $attachments,
            index: (int) $identifier,
            key: $this->keyPrefix.':'.$identifier,
            runId: $this->runId,
            userInput: $this->userInput,
        );

        if (! $this->handle->isPerChunk()) {
            $this->call($row);
        }

        return $row;
    }

    /** @param  array<int, RowResult>  $produced */
    public function commitChunk(array $produced): void
    {
        if ($this->handle->isPerChunk()) {
            $this->call($produced);
        }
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

    private function call(RowResult|array $payload): void
    {
        $handler = $this->handle->getHandler();

        if ($handler instanceof Closure) {
            $handler($payload);

            return;
        }

        /** @var RowHandler|ChunkHandler $instance */
        $instance = $this->resolved ??= app($handler);
        $instance->handle($payload);
    }
}
