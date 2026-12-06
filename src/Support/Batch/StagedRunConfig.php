<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;

/**
 * What {@see AiGenerator::fromStagedRun()} needs to rebuild a staged run's
 * generator without the original instance (spec 60): the worker's
 * {@see BatchRunConfig} (schema, destination as class-strings, provider, model,
 * options, retries) plus what only a generator has — the resolved prompt, the
 * rows mode, run-level attachments and the sanitizers. No closures: every part
 * that is one (or holds one) is left out here, and the run's meta lists it
 * under `review.restore` for the configurator to put back.
 *
 * Stored encrypted on the run (`meta.review.config`), so it cannot be tampered
 * with before it is unserialised. It also holds the configurator class, the parts
 * it must restore and the parts nothing can: the plain copies in `meta.review` are for reading
 * without decrypting (e.g. an index of reviewable runs) and must match.
 */
final readonly class StagedRunConfig
{
    public const ROWS_SCRATCH = 'scratch';

    public const ROWS_BATCHED = 'batched';

    public const ROWS_PER_ROW = 'per_row';

    /**
     * @param  self::ROWS_*  $rowsMode
     * @param  array<int, string>  $contextColumns
     * @param  array<int, array<string, mixed>>  $attachments  File::toArray() payloads
     * @param  array<string, Sanitizer>  $fieldSanitizers
     * @param  class-string<CompletionMessage>|null  $completionMessage
     * @param  class-string<StagedRunConfigurator>|null  $configurator  the trusted copy; `meta.review.configurator` must match it
     * @param  array<int, string>  $restore  the parts the configurator must restore (trusted copy of `meta.review.restore`)
     * @param  array<int, string>  $blockers  the parts nothing can restore (trusted copy of `meta.review.blockers`)
     * @param  string|null  $runId  the run it was stored on; a config copied onto another run is refused
     */
    public function __construct(
        public BatchRunConfig $run,
        public ?string $prompt,
        public string $rowsMode,
        public int $perCall,
        public array $contextColumns,
        public int $recordCount,
        public bool $destinationStored,
        public array $attachments = [],
        public ?Sanitizer $sanitizer = null,
        public array $fieldSanitizers = [],
        public ?string $completionMessage = null,
        public ?string $configurator = null,
        public array $restore = [],
        public array $blockers = [],
        public ?string $runId = null,
    ) {}
}
