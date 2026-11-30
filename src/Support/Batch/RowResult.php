<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Laravel\Ai\Files\File;

/**
 * One generated row handed to a Handle destination.
 *
 * Serialisable (plain data only) and always built by Solaris. `attachments`
 * holds the row's own files in one-call-per-row mode (run-level files are not
 * repeated) and is [] in batched mode. `index` is run-wide; `key` is "{runId}:{index}"
 * (a per-run UUID stands in for runId when the run is untracked).
 */
final readonly class RowResult
{
    /**
     * @param  array<string, mixed>  $output
     * @param  array<int, File>  $attachments
     * @param  array<string, mixed>  $userInput
     */
    public function __construct(
        public array $output,
        public mixed $source,
        public array $attachments,
        public int $index,
        public string $key,
        public ?string $runId,
        public array $userInput,
    ) {}
}
