<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Enums\Lab;
use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\RetryDecider;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Support\Concerns\UnserializesWithDefaults;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Support\Metadata\ClosureFieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;

/**
 * Pure-scalar snapshot of an AiGenerateAction's records-loop configuration —
 * everything a worker needs to rebuild the agent + schema + write-back WITHOUT
 * any closure or live model. Serializes cleanly into ProcessChunkJob.
 *
 * The optional SanitizerExecutor carries class-based sanitizers to the worker; a
 * closure sanitizer is rejected at dispatch (it cannot serialise). The
 * destination's afterWritten / afterChunkWritten hooks travel as class-strings
 * only (a closure hook is rejected at dispatch too); the worker resolves them
 * from the container.
 *
 * A Handle destination (spec 52) travels as its handler class-string plus the
 * per-row / per-chunk flag (a closure handler is rejected at dispatch). A custom
 * ->schema() closure is resolved at dispatch into its `array<string, Type>`
 * property map, which serialises; the worker wraps it in the records envelope.
 *
 * `onePerCall` (spec 53) marks a one-call-per-row run: each job carries one row,
 * and the worker sends the schema as-is (custom map or forModel property map)
 * with no records envelope.
 *
 * `throttleWindowMinutes` (spec 54) is the throttled run's retry window, fixed at
 * dispatch and stretched to cover the run's size; null falls back to config.
 *
 * `actionClass` (spec 55) is the generator's source class, reported on the
 * worker's usage events.
 *
 * `aiRetries` / `aiBackoff` (spec 55) are the run's AI-call retry settings.
 *
 * `handlerTries` / `handlerBackoff` / `handlerRetryWhen` (spec 55) are the Handle's
 * retry settings; the decider travels as a RetryDecider class-string only (a
 * closure is rejected at dispatch).
 *
 * `collectResults` (spec 56) turns result collection on for the worker's
 * terminal (write or Handle).
 *
 * `staging` (spec 60) marks a queued staging run: the worker stages its rows
 * through a {@see StagingWriter} instead of the destination, with the generator
 * rebuilt from the run ({@see AiGenerator::fromStagedRun()}).
 *
 * `rebuildConfig` (spec 60) is set on a plain queued run with a
 * ->reviewUsing() configurator: the generator's {@see StagedRunConfig},
 * encrypted with the app key (so the configurator class in it cannot be
 * swapped). The worker rebuilds the generator from it and applies the
 * configurator ({@see AiGenerator::fromQueuedRunConfig()}), so the tools and
 * the closures it restores (handler, sanitizer, write hooks) are used;
 * `sanitizers` is then null — the worker takes them from that generator.
 *
 * `fieldMetadata` (spec 61) is the run's class field metadata: the worker wraps
 * the row schema in its envelopes and unwraps every returned record. A
 * {@see ClosureFieldMetadata} never travels (rejected at dispatch, or restored
 * by the configurator of a worker that rebuilds the generator).
 *
 * `extract` (spec 68) marks a Rows::extract() run, whose schema differs slightly.
 *
 * `runData` (spec 70) is the app's own data for its handlers and hooks; it never
 * goes into a prompt.
 *
 * `fixedAttributes` (spec 70) are the app's own values on every created record;
 * their columns are in `exceptColumns` too, which keeps them out of the schema.
 */
final readonly class BatchRunConfig
{
    use UnserializesWithDefaults;

    /**
     * @param  array<int, string>  $onlyColumns
     * @param  array<int, string>  $exceptColumns
     * @param  array<string, string>  $columnHints
     * @param  array<string, array<int, string>>  $columnEnums
     * @param  Lab|array<mixed>|string|null  $provider
     * @param  class-string<AfterWritten>|null  $afterWritten
     * @param  class-string<AfterChunkWritten>|null  $afterChunkWritten
     * @param  class-string<RowHandler>|class-string<ChunkHandler>|null  $handler
     * @param  array<string, Type>|null  $customSchema
     * @param  array<string, mixed>  $userInput
     * @param  class-string  $actionClass
     * @param  int|array<int, int>  $aiBackoff
     * @param  int|array<int, int>  $handlerBackoff
     * @param  class-string<RetryDecider>|null  $handlerRetryWhen
     * @param  array<string, mixed>  $runData
     * @param  array<string, mixed>  $fixedAttributes
     * @param  array<string, array<string, mixed>>  $providerOptions
     */
    public function __construct(
        public string $actionName,
        public ?string $modelClass,
        public array $onlyColumns,
        public array $exceptColumns,
        public array $columnHints,
        public array $columnEnums,
        public string $identifierKey,
        public ?string $writeTerminal,
        public Lab|array|string|null $provider,
        public ?string $model,
        public ?int $timeout,
        public string $runId,
        public ?float $temperature,
        public ?int $maxTokens,
        public ?int $maxSteps,
        public ?float $topP,
        public string $actionClass,
        public ?SanitizerExecutor $sanitizers = null,
        public ?string $afterWritten = null,
        public ?string $afterChunkWritten = null,
        public ?string $handler = null,
        public bool $handlerPerChunk = false,
        public ?array $customSchema = null,
        public array $userInput = [],
        public bool $onePerCall = false,
        public ?string $queue = null,
        public ?string $connection = null,
        public ?int $throttlePerMinute = null,
        public string $throttleKey = 'solaris',
        public ?int $throttleWindowMinutes = null,
        public int $aiRetries = 0,
        public int|array $aiBackoff = [5, 30, 120],
        public int $handlerTries = 1,
        public int|array $handlerBackoff = [5, 30, 120],
        public ?string $handlerRetryWhen = null,
        public bool $collectResults = false,
        public bool $staging = false,
        public ?string $rebuildConfig = null,
        public ?FieldMetadata $fieldMetadata = null,
        public bool $extract = false,
        public array $runData = [],
        public array $fixedAttributes = [],
        public bool $strictSchema = false,
        public array $providerOptions = [],
    ) {}

    public function generationOptions(): GenerationOptions
    {
        return new GenerationOptions(
            temperature: $this->temperature,
            maxTokens: $this->maxTokens,
            maxSteps: $this->maxSteps,
            topP: $this->topP,
            strictSchema: $this->strictSchema,
            providerOptions: $this->providerOptions,
        );
    }
}
