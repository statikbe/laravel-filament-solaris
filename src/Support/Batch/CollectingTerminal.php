<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

/**
 * A {@see RowTerminal} that can turn a chunk's committed rows into
 * {@see CollectedResult}s (spec 56). Kept apart from RowTerminal so the
 * collection plumbing stays internal to the terminals that support it.
 *
 * @internal
 */
interface CollectingTerminal
{
    /**
     * The results of a chunk's committed rows, one per row in the given order;
     * [] when collection is off. Called once per chunk after commitChunk()
     * succeeded, so the terminal can drop what it kept for the chunk.
     *
     * @param  array<int, array{0: int, 1: mixed}>  $rows  [run-wide index, what writeRow() returned]
     * @return array<int, CollectedResult>
     */
    public function collectedResults(array $rows): array;
}
