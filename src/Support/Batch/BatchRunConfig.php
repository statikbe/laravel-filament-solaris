<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Enums\Lab;
use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\RetryDecider;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;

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
 * worker's usage events; null (an older payload) falls back to ProcessChunkJob.
 *
 * `aiRetries` / `aiBackoff` (spec 55) are the run's AI-call retry settings; an
 * older payload restores them off.
 *
 * `handlerTries` / `handlerBackoff` / `handlerRetryWhen` (spec 55) are the Handle's
 * retry settings; the decider travels as a RetryDecider class-string only (a
 * closure is rejected at dispatch). An older payload restores one attempt.
 *
 * `collectResults` (spec 56) turns result collection on for the worker's
 * terminal (write or Handle); an older payload restores it off.
 */
final readonly class BatchRunConfig
{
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
     * @param  class-string|null  $actionClass
     * @param  int|array<int, int>  $aiBackoff
     * @param  int|array<int, int>  $handlerBackoff
     * @param  class-string<RetryDecider>|null  $handlerRetryWhen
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
        public ?string $actionClass = null,
        public int $aiRetries = 0,
        public int|array $aiBackoff = [5, 30, 120],
        public int $handlerTries = 1,
        public int|array $handlerBackoff = [5, 30, 120],
        public ?string $handlerRetryWhen = null,
        public bool $collectResults = false,
    ) {}

    /**
     * Restore every property from the payload, giving a field the payload lacks
     * its constructor default: a job queued by an older release (e.g. 0.4.1,
     * which ended at `sanitizers`) still runs after an upgrade.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        foreach ((new \ReflectionMethod(self::class, '__construct'))->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, $data)) {
                $this->{$name} = $data[$name];
            } elseif ($parameter->isDefaultValueAvailable()) {
                $this->{$name} = $parameter->getDefaultValue();
            }
        }
    }
}
