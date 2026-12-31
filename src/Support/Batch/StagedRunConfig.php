<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Support\Concerns\UnserializesWithDefaults;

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
    use UnserializesWithDefaults;

    public const ROWS_SCRATCH = 'scratch';

    /** Records read from the input (Rows::extract()). */
    public const ROWS_EXTRACT = 'extract';

    public const ROWS_BATCHED = 'batched';

    public const ROWS_PER_ROW = 'per_row';

    /** Parts a configurator must restore ({@see $restoreParts}). */
    public const PART_HANDLER = 'handler';

    public const PART_RETRY_WHEN = 'retryWhen';

    public const PART_AFTER_WRITTEN = 'afterWritten';

    public const PART_AFTER_CHUNK_WRITTEN = 'afterChunkWritten';

    public const PART_TOOLS = 'tools';

    /** A closure field metadata (spec 61). */
    public const PART_FIELD_METADATA = 'fieldMetadata';

    /** Only the review page and the staged rebuild need these; a queued job carries its prompts and files. */
    public const PART_PROMPT = 'prompt';

    public const PART_ATTACHMENTS = 'attachments';

    public const STAGED_ONLY_PARTS = [self::PART_PROMPT, self::PART_ATTACHMENTS];

    /** In {@see $restoreSanitizers}: the default (all-fields) sanitizer. */
    public const DEFAULT_SANITIZER = '*';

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
     * @param  array<int, string>  $restoreParts  machine-readable `restore` (self::PART_* values): what the rebuilt generator must have again after configure(); an unknown part fails closed
     * @param  array<int, string>  $restoreSanitizers  the closure sanitizers left out, by field ({@see DEFAULT_SANITIZER} for the default one); each must be back after configure()
     * @param  array{type: string, key: string}|null  $tenant  the Filament tenant it was staged in ({@see StagedRunTenant}); trusted copy of `meta.review.tenant`
     * @param  string|null  $fieldMetadataInstructions  the field metadata instructions, resolved (spec 61); the metadata itself travels on {@see BatchRunConfig::$fieldMetadata}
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
        public array $restoreParts = [],
        public array $restoreSanitizers = [],
        public ?array $tenant = null,
        public ?string $fieldMetadataInstructions = null,
    ) {}

    /** The same config without the run-level files, for a run that is closed (spec 69). */
    public function withoutAttachments(): self
    {
        return $this->withAttachments([]);
    }

    /** @param  array<int, array<string, mixed>>  $attachments  File::toArray() payloads */
    public function withAttachments(array $attachments): self
    {
        return new self(...[...get_object_vars($this), 'attachments' => $attachments]);
    }
}
