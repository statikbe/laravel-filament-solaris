<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Files\File;

/**
 * Where the records loop hands each reconciled row: write it, commit the chunk,
 * then run the per-row and per-chunk follow-ups on what the write produced. The
 * {@see BatchProcessor} owns the collection and the hook-error capture.
 *
 * @internal
 */
interface RowTerminal
{
    /**
     * Write/handle one row; returns what the row produced (collected). Throws on failure.
     *
     * @param  array<string, mixed>|Model|null  $input  the matched source row; null on the from-scratch path
     * @param  array<string, mixed>  $attrs  the AI output for the row, identifier key stripped
     * @param  array<int, File>  $attachments  the row's own files (one-call-per-row mode); [] in batched mode
     * @param  array<string, array<string, mixed>>  $metadata  the row's per-field metadata (spec 61); [] without field metadata
     */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = [], array $metadata = []): mixed;

    /** Per-row follow-up on what writeRow() returned. May throw. */
    public function afterRow(mixed $produced): void;

    /**
     * Commit the chunk's produced rows; throw to fail all of them. Runs after
     * the per-row step and before afterChunk(). Write terminals: no-op.
     *
     * @param  array<int, mixed>  $produced  what writeRow() returned for the chunk's written rows
     */
    public function commitChunk(array $produced): void;

    /** Prefix for a writeRow()/commitChunk() failure reason, e.g. 'write error: '. */
    public function failurePrefix(): string;

    /** True: identifiers handed to writeRow() and failure identifiers are run-wide (offset + _index). */
    public function usesRunWideIdentifiers(): bool;

    /** @param  array<int, mixed>  $produced  what writeRow() returned for the chunk's committed rows. May throw. */
    public function afterChunk(array $produced): void;
}
