<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Database\Eloquent\Model;

/**
 * Where the records loop hands each reconciled row: write it, then run the
 * per-row and per-chunk follow-ups on what the write produced. The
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
     */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs): mixed;

    /** Per-row follow-up on what writeRow() returned. May throw. */
    public function afterRow(mixed $produced): void;

    /** @param  array<int, mixed>  $produced  what writeRow() returned for the chunk's written rows. May throw. */
    public function afterChunk(array $produced): void;
}
