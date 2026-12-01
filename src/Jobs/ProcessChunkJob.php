<?php

namespace Statikbe\FilamentSolaris\Jobs;

use Closure;
use DateTimeInterface;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Ai\Files\File;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Events\SolarisBatchProgressed;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\AgentCaller;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\HandlerTerminal;
use Statikbe\FilamentSolaris\Support\Batch\JobInterruptedException;
use Statikbe\FilamentSolaris\Support\Batch\RecordsSchemaBuilder;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\CompositeBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Statikbe\FilamentSolaris\Support\ModelSchemaResolver;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFakeException;
use Throwable;

/**
 * One queued chunk of a records-loop run: rebuild the agent from BatchRunConfig
 * (no closures), generate synchronously, reconcile + write through the shared
 * BatchProcessor, persist outcomes via DatabaseBatchSink. tries = 1 — createRecords
 * is not idempotent, so we never silently re-create on retry (spec 30 §7).
 *
 * A Handle run (spec 52) hands rows to the handler class through a
 * HandlerTerminal keyed on the run id; `chunkOffset` (rows before this chunk)
 * keeps its RowResult indexes run-wide across jobs.
 *
 * A throttled job (spec 54) passes the shared `solaris` RateLimited middleware
 * (skipped when it runs as a SyncJob: sync, deferred, background, failover-to-sync).
 * A release counts as an attempt, so it lives until retryUntil() (now + the run's
 * throttle window) with maxExceptions = 1. A hard-crashed job may be picked up
 * again inside that window: safe up to the AI call, so a "writing started" cache
 * marker is set just before the first write, and a re-run that finds it fails
 * instead of writing twice.
 *
 * With `collectResults` (spec 56) the terminal collects one result per accepted
 * row, keyed "{runId}:{index}" on the run-wide index; the DatabaseBatchSink stores
 * them. Off (also for an older payload), the results table is never touched.
 *
 * A job that throws inside handle() records its rows as failed before rethrowing:
 * Laravel's batch bookkeeping (which may run FinalizeRun) runs before failed().
 */
class ProcessChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels {
        SerializesModels::__unserialize as restoreSerializedProperties;
    }

    public int $tries = 1;

    /** 1 for a throttled job (a real exception still fails it at once); null otherwise. */
    public ?int $maxExceptions = null;

    /** Unix timestamp a throttled job may be retried until (fixed at construction). */
    private ?int $retryUntilTimestamp = null;

    /** Stable across attempts: keys the "writing started" marker. */
    private string $markerId;

    /** The run's user for the usage events; false = not looked up yet (see runUser()). */
    private Authenticatable|false|null $runUser = false;

    /**
     * @param  array<int, array<string, mixed>>  $rowDescriptors
     * @param  array<int, array<string, mixed>>  $attachments  serialized File::toArray() payloads
     * @param  int  $chunkOffset  run-wide position of this chunk's first row (0 for a single call)
     * @param  array<int, array<string, mixed>>  $rowAttachments  one call per row: serialized File::toArray() payloads of this job's one row
     */
    public function __construct(
        public BatchRunConfig $config,
        public string $prompt,
        public array $rowDescriptors,
        public array $attachments = [],
        public int $chunkOffset = 0,
        public array $rowAttachments = [],
    ) {
        $this->markerId = (string) Str::uuid();

        $this->applyThrottleWindow();
    }

    /**
     * Restore through SerializesModels, then default every property added since
     * 0.4.1 that an older payload lacks, so a job queued before an upgrade runs.
     *
     * @param  array<string, mixed>  $values
     */
    public function __unserialize(array $values): void
    {
        $this->restoreSerializedProperties($values);

        $defaults = ['attachments' => [], 'chunkOffset' => 0, 'rowAttachments' => []];

        foreach ($defaults as $property => $default) {
            if (! (new \ReflectionProperty($this, $property))->isInitialized($this)) {
                $this->{$property} = $default;
            }
        }

        // Deterministic, so every instance of the same old payload (handle() and failed()) shares one marker.
        if (! (new \ReflectionProperty($this, 'markerId'))->isInitialized($this)) {
            $this->markerId = hash('xxh128', $this->config->runId.':'.$this->chunkOffset.':'.serialize($this->rowDescriptors));
        }

        $this->applyThrottleWindow();
    }

    private function applyThrottleWindow(): void
    {
        if ($this->isThrottled() && $this->retryUntilTimestamp === null) {
            $this->maxExceptions = 1;
            $this->retryUntilTimestamp = now()->addMinutes($this->throttleWindowMinutes())->getTimestamp();
        }
    }

    /** The run's throttle window (stretched at dispatch), or the config value for an older payload. */
    private function throttleWindowMinutes(): int
    {
        return $this->config->throttleWindowMinutes ?? FilamentSolaris::config()->getThrottleWindowMinutes();
    }

    /**
     * Read at run time, after the job instance is set. Every SyncQueue-based
     * driver runs it as a SyncJob, where a release would silently drop it.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if (! $this->isThrottled() || $this->job instanceof SyncJob) {
            return [];
        }

        return [new RateLimited('solaris')];
    }

    public function retryUntil(): ?DateTimeInterface
    {
        return $this->retryUntilTimestamp === null ? null : Carbon::createFromTimestamp($this->retryUntilTimestamp);
    }

    public function markerId(): string
    {
        return $this->markerId;
    }

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $collector = new InMemoryBatchSink;

        try {
            $this->process($collector);
        } catch (Throwable $e) {
            // Record now: Laravel's batch bookkeeping may finalise the run before failed() runs.
            $this->recordJobFailure($e);

            throw $e;
        }

        // failed() runs on a fresh unserialised instance, so remember this in the cache.
        Cache::put($this->recordedKey(), true, now()->addMinutes($this->throttleWindowMinutes()));

        try {
            SolarisBatchProgressed::dispatch(
                $this->config->runId,
                $this->config->actionName,
                $collector->succeeded(),
                count($collector->failures()),
                count($collector->discarded()),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function process(InMemoryBatchSink $collector): void
    {
        if ($this->isThrottled() && Cache::has($this->markerKey())) {
            throw self::interruptedAfterWriting();
        }

        $sink = new CompositeBatchSink([$collector, new DatabaseBatchSink($this->config->runId)]);

        $processor = new BatchProcessor(
            $this->config->identifierKey,
            fn (array $batch): BatchResponse => $this->generate(),
            $this->terminal(),
            $sink,
        );

        if ($this->config->onePerCall) {
            // One job == one row: the prompt is that row's, the schema has no envelope.
            $processor->processEach(
                $this->rowDescriptors,
                fn (): array => $this->rehydrate($this->rowAttachments),
                fn (array $row, array $rowFiles): array => $this->generateOne($row, $rowFiles),
                $this->chunkOffset,
            );
        } elseif ($this->rowDescriptors === []) {
            $this->processFromScratch($processor, $sink);
        } else {
            // One job == one chunk: a batchSize >= count keeps it a single chunk.
            $processor->process($this->rowDescriptors, max(1, count($this->rowDescriptors)), $this->chunkOffset);
        }
    }

    /**
     * The job failed as a whole (throttle window exceeded, a hard crash on its last
     * attempt; an in-handle throw was already recorded by handle()). Laravel may
     * call this after the run was finalised. Never throws.
     */
    public function failed(Throwable $e): void
    {
        $this->recordJobFailure($e);
    }

    /**
     * Record every row as failed so the run's counts add up and the failure report
     * shows them. Skipped once the job's outcome is recorded (cache marker), so no
     * row is counted twice. Never throws.
     */
    private function recordJobFailure(Throwable $e): void
    {
        try {
            if (Cache::has($this->recordedKey())) {
                return;
            }

            $reason = 'job failed: '.$e->getMessage();

            $failures = $this->rowDescriptors === []
                ? [new FailedRecord(null, $reason, null)]
                : $this->failedRows($reason);

            (new DatabaseBatchSink($this->config->runId))->record(new BatchOutcome(0, $failures));

            Cache::put($this->recordedKey(), true, now()->addMinutes($this->throttleWindowMinutes()));
        } catch (Throwable $internal) {
            report($internal);
        }
    }

    /** @return array<int, FailedRecord> */
    private function failedRows(string $reason): array
    {
        $runWide = $this->config->onePerCall || $this->config->handler !== null;
        $failures = [];

        foreach (array_values($this->rowDescriptors) as $position => $descriptor) {
            $identifier = match (true) {
                $runWide => $this->chunkOffset + $position,
                $this->config->identifierKey === '_index' => $position,
                default => $descriptor[$this->config->identifierKey] ?? null,
            };

            $failures[] = new FailedRecord($identifier, $reason, $descriptor);
        }

        return $failures;
    }

    /**
     * Single-call / from-scratch (no input rows): generate once and write every
     * returned record (with the destination's hooks) through the shared
     * BatchProcessor, recording the outcome to the sink instead of notifying.
     */
    private function processFromScratch(BatchProcessor $processor, CompositeBatchSink $sink): void
    {
        try {
            $response = $this->generate();
        } catch (BatchGenerationException $e) {
            $sink->record(new BatchOutcome(0, [new FailedRecord(null, $e->getMessage(), null)], []));

            return;
        }

        $sink->record($processor->writeAll($response));
    }

    /**
     * The chunk's AI call, retried in place per the run's AI-call retries (spec 55).
     * A final failure becomes a BatchGenerationException carrying the original as
     * previous, so the processor fails the chunk with its message.
     */
    private function generate(): BatchResponse
    {
        if (AiGenerateActionFake::isActive()) {
            try {
                $raw = $this->aiRetries()->run(fn (): array => $this->fakeResponse([], $this->rowDescriptors));
            } catch (AiGenerateActionFakeException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new BatchGenerationException($e->getMessage(), (int) $e->getCode(), $e);
            }

            $this->markWritingStarted();

            return BatchResponse::fromArray($raw);
        }

        $agent = $this->makeAgent();

        try {
            $files = $this->rehydrateAttachments();
            $response = $this->aiRetries()->run(fn (): StructuredAgentResponse => $this->callAgent($agent, $files));
        } catch (Throwable $e) {
            // A rehydrate or AI failure fails the chunk, not the job.
            throw new BatchGenerationException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $this->markWritingStarted();

        return BatchResponse::fromArray($response->toArray());
    }

    /**
     * One call per row: the row's single object (no records envelope). Files sent
     * are the run-level ones, then the row's own. Retried in place per the run's
     * AI-call retries; a final throw fails only this row (`AI call error: …`, via
     * BatchProcessor::processEach()).
     *
     * @param  array<string, mixed>  $row  the row descriptor
     * @param  array<int, File>  $rowFiles
     * @return array<string, mixed>
     */
    private function generateOne(array $row, array $rowFiles): array
    {
        $files = [...$this->rehydrateAttachments(), ...$rowFiles];

        if (AiGenerateActionFake::isActive()) {
            $raw = $this->aiRetries()->run(fn (): array => $this->fakeResponse($files, [$row]));

            $this->markWritingStarted();

            return $raw;
        }

        $agent = $this->makeAgent();

        $response = $this->aiRetries()->run(fn (): StructuredAgentResponse => $this->callAgent($agent, $files))->toArray();

        $this->markWritingStarted();

        return $response;
    }

    /**
     * One faked AI call: the next canned response, recorded; a Throwable entry or
     * a simulated error is thrown.
     *
     * @param  array<int, File>  $files
     * @param  array<int, array<string, mixed>>  $batch
     * @return array<string, mixed>
     */
    private function fakeResponse(array $files, array $batch): array
    {
        $fake = AiGenerateActionFake::getInstance();
        $response = $fake->nextResponse();
        $fake->recordCall($this->config->actionName, $response instanceof Throwable ? [] : $response, [], $files, $batch);

        if ($response instanceof Throwable) {
            throw $response;
        }

        if ($fake->shouldSimulateError()) {
            throw new \RuntimeException($fake->getErrorMessage());
        }

        return $response;
    }

    private function makeAgent(): SolarisAgent
    {
        $agent = (new SolarisAgent)->configure($this->prompt, [], $this->schemaResolver());
        $agent->withTemperature($this->config->temperature)
            ->withMaxTokens($this->config->maxTokens)
            ->withMaxSteps($this->config->maxSteps)
            ->withTopP($this->config->topP);

        return $agent;
    }

    /** The run's AI-call retries (spec 55); off for an older payload. */
    private function aiRetries(): RetryPolicy
    {
        return RetryPolicy::forAiCalls(
            $this->config->aiRetries,
            $this->config->aiBackoff,
            FilamentSolaris::config()->getRetryMaxWaitSeconds(),
        );
    }

    /**
     * The AI call with usage events (spec 55): action name/class from the config,
     * the run's user (see runUser()), no Livewire component. Throws AiException.
     *
     * @param  array<int, File>  $files
     */
    private function callAgent(SolarisAgent $agent, array $files): StructuredAgentResponse
    {
        return AgentCaller::call(
            $agent,
            $this->prompt,
            $files,
            $this->config->provider,
            $this->config->model,
            $this->config->timeout,
            $this->config->actionName,
            $this->config->actionClass ?? self::class,
            $this->runUser(),
            null,
        );
    }

    /**
     * The run's user for the usage events: looked up once per job, and only when
     * a usage listener is registered (nobody reads it otherwise).
     */
    private function runUser(): ?Authenticatable
    {
        if ($this->runUser !== false) {
            return $this->runUser;
        }

        if (! Event::hasListeners(SolarisResponseReceived::class) && ! Event::hasListeners(SolarisResponseFailed::class)) {
            return $this->runUser = null;
        }

        $user = SolarisBatchRun::find($this->config->runId)?->getUser();

        return $this->runUser = $user instanceof Authenticatable ? $user : null;
    }

    private function isThrottled(): bool
    {
        return $this->config->throttlePerMinute !== null;
    }

    private function recordedKey(): string
    {
        return 'solaris:job:'.$this->markerId.':recorded';
    }

    private function markerKey(): string
    {
        return 'solaris:job:'.$this->markerId.':writing';
    }

    /**
     * Throttled only: set right after a successful AI response, before the first
     * write / handler call — from here on a re-run would write twice. Fails when
     * another instance of this job set it meanwhile (it is writing already).
     */
    private function markWritingStarted(): void
    {
        if ($this->isThrottled() && ! Cache::add($this->markerKey(), true, $this->throttleWindowMinutes() * 60)) {
            throw self::interruptedAfterWriting();
        }
    }

    private static function interruptedAfterWriting(): JobInterruptedException
    {
        return JobInterruptedException::afterWritingStarted();
    }

    /**
     * The run-level files, rehydrated.
     *
     * @return array<int, File>
     */
    private function rehydrateAttachments(): array
    {
        return $this->rehydrate($this->attachments);
    }

    /**
     * @param  array<int, array<string, mixed>>  $payloads  serialized File::toArray() payloads
     * @return array<int, File>
     */
    private function rehydrate(array $payloads): array
    {
        return array_values(array_filter(array_map(
            static fn (array $data): ?File => File::fromArray($data),
            $payloads,
        )));
    }

    private function terminal(): RowTerminal
    {
        $handler = $this->config->handler;

        if ($handler === null) {
            return $this->writer();
        }

        $handle = ($this->config->handlerPerChunk ? Handle::bulk($handler) : Handle::using($handler))
            ->tries($this->config->handlerTries)
            ->backoff($this->config->handlerBackoff)
            ->collectResults($this->config->collectResults);

        if ($this->config->handlerRetryWhen !== null) {
            $handle->retryWhen($this->config->handlerRetryWhen);
        }

        return new HandlerTerminal(
            $handle,
            $this->config->runId,
            $this->config->runId,
            $this->config->userInput,
            $this->config->sanitizers,
        );
    }

    private function writer(): RecordWriter
    {
        $modelClass = $this->config->modelClass;
        $terminal = $this->config->writeTerminal;

        if ($modelClass === null || $terminal === null) {
            throw new \RuntimeException('ProcessChunkJob requires a model class + write terminal for write-back.');
        }

        return new RecordWriter(
            $modelClass,
            $terminal,
            $this->config->sanitizers,
            $this->config->afterWritten,
            $this->config->afterChunkWritten,
            $this->config->collectResults,
            $this->config->runId,
        );
    }

    /** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
    private function schemaResolver(): Closure
    {
        $config = $this->config;

        return function (JsonSchemaTypeFactory $schema) use ($config): array {
            if ($config->onePerCall) {
                return $this->perRowSchema($schema);
            }

            if ($config->customSchema !== null) {
                return (new RecordsSchemaBuilder)->buildFromProperties($schema, $config->customSchema, $config->identifierKey);
            }

            /** @var class-string<Model> $modelClass */
            $modelClass = $config->modelClass;

            return (new RecordsSchemaBuilder)->build(
                $schema,
                $modelClass,
                $config->identifierKey,
                $config->onlyColumns,
                $config->exceptColumns,
                $config->columnHints,
                $config->columnEnums,
            );
        };
    }

    /**
     * One call per row: the response schema as-is — the resolved custom map, or
     * the forModel() property map — with no records/failed envelope.
     *
     * @return array<string, mixed>
     */
    private function perRowSchema(JsonSchemaTypeFactory $schema): array
    {
        $config = $this->config;

        if ($config->customSchema !== null) {
            return $config->customSchema;
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $config->modelClass;

        return (new ModelSchemaResolver)->resolve(
            $schema,
            $modelClass,
            $config->onlyColumns,
            $config->exceptColumns,
            $config->columnHints,
            $config->columnEnums,
        );
    }
}
