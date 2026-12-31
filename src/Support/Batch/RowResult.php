<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Support\Concerns\UnserializesWithDefaults;

/**
 * One generated row handed to a Handle destination.
 *
 * Always built by Solaris. `attachments` holds the row's own files as laravel/ai
 * `File` objects in one-call-per-row mode (run-level files are not repeated) and
 * is [] in batched mode; they serialise with PHP serialize(), and
 * `File::toArray()` is their portable form. `index` is run-wide; `key` is "{runId}:{index}"
 * (a per-run UUID stands in for runId when the run is untracked).
 *
 * `output` holds plain values; with `->fieldMetadata()` on (spec 61) `metadata`
 * holds each field's metadata (field => keys, e.g. `['evidence' => 'derived']`),
 * and is [] without it. `runData` is the run's private data ({@see AiGenerator::runData()}).
 */
final readonly class RowResult
{
    use UnserializesWithDefaults;

    /**
     * @param  array<string, mixed>  $output
     * @param  array<int, File>  $attachments
     * @param  array<string, mixed>  $userInput
     * @param  array<string, array<string, mixed>>  $metadata
     * @param  array<string, mixed>  $runData
     */
    public function __construct(
        public array $output,
        public mixed $source,
        public array $attachments,
        public int $index,
        public string $key,
        public ?string $runId,
        public array $userInput,
        public array $metadata = [],
        public array $runData = [],
    ) {}
}
