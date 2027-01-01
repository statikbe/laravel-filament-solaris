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
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Ai\Files\File;
use Laravel\Ai\Responses\StructuredAgentResponse;
use LogicException;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Events\SolarisBatchProgressed;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\AiCallDescriptor;
use Statikbe\FilamentSolaris\Support\AiCaller;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\BatchSink;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\FieldEnvelopes;
use Statikbe\FilamentSolaris\Support\Batch\HandlerTerminal;
use Statikbe\FilamentSolaris\Support\Batch\JobInterruptedException;
use Statikbe\FilamentSolaris\Support\Batch\RecordsSchemaBuilder;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\CompositeBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\StagingWriter;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;
use Statikbe\FilamentSolaris\Support\ModelSchemaResolver;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;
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
 * them. Off, the results table is never touched.
 *
 * A job that throws inside handle() records its rows as failed before rethrowing:
 * Laravel's batch bookkeeping (which may run FinalizeRun) runs before failed().
 */
class ProcessChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** 1 for a throttled job (a real exception still fails it at once); null otherwise. */
    public ?int $maxExceptions = null;

    /** Unix timestamp a throttled job may be retried until (fixed at construction). */
    private ?int $retryUntilTimestamp = null;

    /** Stable across attempts: keys the "writing started" marker. */
    private string $markerId;

    /** The run's user for the usage events; false = not looked up yet (see runUser()). */
    private Authenticatable|false|null $runUser = false;

    /** Staging, or a run with a configurator: the tools of the generator rebuilt from the run (set in handle(), never serialised with the job). */
    private ?iterable $tools = null;

    /** Staging, or a run with a configurator: the field metadata of the rebuilt generator; false = not rebuilt, the config's applies (set in handle(), never serialised with the job). */
    private FieldMetadata|false|null $rebuiltFieldMetadata = false;

    /**
     * Rows of the chunk the context-column guard failed at dispatch (spec 62),
     * by their position in `rowDescriptors`, with the reason: the prompt was
     * rendered without them, so they fail here without being sent. A plain
     * property with a default, so a job queued before it existed still reads.
     *
     * @var array<int, string>
     */
    public array $skippedRows = [];

    /**
     * @param  array<int, array<string, mixed>>  $rowDescriptors
     * @param  array<int, array<string, mixed>>  $attachments  serialized File::toArray() payloads
     * @param  int  $chunkOffset  run-wide position of this chunk's first row (0 for a single call)
     * @param  array<int, array<string, mixed>>  $rowAttachments  one call per row: serialized File::toArray() payloads of this job's one row
     * @param  array<int, string>  $skippedRows  see {@see $skippedRows}
     */
    public function __construct(
        public BatchRunConfig $config,
        public string $prompt,
        public array $rowDescriptors,
        public array $attachments = [],
        public int $chunkOffset = 0,
        public array $rowAttachments = [],
        array $skippedRows = [],
    ) {
        $this->skippedRows = $skippedRows;
        $this->markerId = (string) Str::uuid();

        $this->applyThrottleWindow();
    }

    private function applyThrottleWindow(): void
    {
        if ($this->isThrottled()) {
            $this->maxExceptions = 1;
            $this->retryUntilTimestamp = now()->addMinutes($this->throttleWindowMinutes())->getTimestamp();
        }
    }

    /** The run's throttle window (stretched at dispatch), or the config value when the run set none. */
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

        if (! $this->runMatchesMode()) {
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

    /**
     * Defence in depth (spec 60): the job's staging flag must match its run. A
     * staging job only stages into a run that is still `Staging` — one discarded
     * or failed meanwhile (or gone) is left alone; a write job never runs against
     * a `Staging` run (reported, nothing written).
     */
    private function runMatchesMode(): bool
    {
        $staging = SolarisBatchRun::query()->whereKey($this->config->runId)->toBase()->value('status') === BatchRunStatus::Staging->value;

        if ($this->config->staging) {
            return $staging;
        }

        if ($staging) {
            report(new LogicException("ProcessChunkJob: a write job for run {$this->config->runId} refused to run, because the run is staging a review."));

            return false;
        }

        return true;
    }

    private function process(InMemoryBatchSink $collector): void
    {
        if ($this->isThrottled() && Cache::has($this->markerKey())) {
            throw self::interruptedAfterWriting();
        }

        if ($this->config->staging) {
            $this->processStaging($collector);

            return;
        }

        $terminal = $this->config->rebuildConfig === null ? $this->terminal() : $this->configuredTerminal();

        $this->processWith($terminal, new CompositeBatchSink([$collector, new DatabaseBatchSink($this->config->runId)]));
    }

    /**
     * A plain queued run with a ->reviewUsing() configurator (spec 60): rebuild
     * the generator from the job's encrypted config and apply the configurator,
     * then send its tools and write through its destination and sanitizers (the
     * closures it restores included). Once per job, before any AI call.
     */
    private function configuredTerminal(): RowTerminal
    {
        $run = SolarisBatchRun::find($this->config->runId)
            ?? throw new \RuntimeException("ProcessChunkJob: run {$this->config->runId} no longer exists.");

        /** @var string $encrypted */
        $encrypted = $this->config->rebuildConfig;
        $generator = AiGenerator::fromQueuedRunConfig($run, $encrypted, $this->config->userInput);
        $this->tools = $generator->getTools();
        $this->rebuiltFieldMetadata = $generator->getFieldMetadata();

        return $generator->queuedTerminal($run);
    }

    /**
     * A queued staging job (spec 60): rebuild the generator from the run (its
     * configurator restores tools and closure sanitizers) and stage the rows
     * through its StagingWriter, which is both terminal and sink — nothing is
     * written and the run's counts and problems are left alone (a commit
     * records them). Staged rows do not touch the run one by one; the job does
     * once, at its end.
     */
    private function processStaging(InMemoryBatchSink $collector): void
    {
        $run = SolarisBatchRun::find($this->config->runId)
            ?? throw new \RuntimeException("ProcessChunkJob: staging run {$this->config->runId} no longer exists.");

        try {
            $generator = AiGenerator::fromStagedRun($run);
            $this->tools = $generator->getTools();
            $this->rebuiltFieldMetadata = $generator->getFieldMetadata();
            $writer = $generator->queuedStagingWriter($run, $this->rowDescriptors, $this->chunkOffset);

            Model::withoutTouchingOn([SolarisBatchRun::class], fn () => $this->processWith($writer, new CompositeBatchSink([$collector, $writer])));
        } finally {
            $this->keepStagingRunActive();
        }
    }

    /**
     * Bump the run's `updated_at` alone, so pruning can tell a staging that still
     * works from one that died. Never throws: the rows are already staged.
     */
    private function keepStagingRunActive(): void
    {
        rescue(fn () => SolarisBatchRun::query()
            ->whereKey($this->config->runId)
            ->where('status', BatchRunStatus::Staging)
            ->touch());
    }

    private function processWith(RowTerminal $terminal, BatchSink $sink): void
    {
        $processor = new BatchProcessor(
            $this->config->identifierKey,
            fn (array $batch): BatchResponse => $this->generate(array_values($batch)),
            $terminal,
            $sink,
            $this->fieldEnvelopes(),
            $this->skippedRows === [] ? null : fn (array|Model $row, int $position): ?string => $this->skippedRows[$position] ?? null,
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

            // Anything can fail a job; only for its timeout is it clear what the user should know.
            $kind = $e instanceof TimeoutExceededException ? FailureReason::Timeout : FailureReason::Other;

            $failures = $this->rowDescriptors === []
                ? [new FailedRecord(null, $reason, null, isError: true, kind: $kind)]
                : $this->failedRows($reason, $kind);

            (new DatabaseBatchSink($this->config->runId))->record(new BatchOutcome(0, $failures));

            Cache::put($this->recordedKey(), true, now()->addMinutes($this->throttleWindowMinutes()));
        } catch (Throwable $internal) {
            report($internal);
        }
    }

    /** @return array<int, FailedRecord> */
    private function failedRows(string $reason, FailureReason $kind): array
    {
        // A Handle run (no write terminal) keys failures run-wide, its handler class or restored closure alike.
        $runWide = $this->config->onePerCall || $this->config->handler !== null || $this->config->writeTerminal === null;
        $failures = [];

        foreach (array_values($this->rowDescriptors) as $position => $descriptor) {
            $identifier = match (true) {
                $runWide => $this->chunkOffset + $position,
                $this->config->identifierKey === '_index' => $position,
                default => $descriptor[$this->config->identifierKey] ?? null,
            };

            $failures[] = new FailedRecord($identifier, $reason, $this->describedRow($descriptor), isError: true, kind: $kind);
        }

        return $failures;
    }

    /**
     * Single-call / from-scratch (no input rows): generate once and write every
     * returned record (with the destination's hooks) through the shared
     * BatchProcessor, recording the outcome to the sink instead of notifying.
     */
    private function processFromScratch(BatchProcessor $processor, BatchSink $sink): void
    {
        try {
            $response = $this->generate();
        } catch (BatchGenerationException $e) {
            $sink->record(new BatchOutcome(0, [FailedRecord::fromAiError(null, $e->getMessage(), null, $e)]));

            return;
        }

        $sink->record($processor->writeAll($response));
    }

    /**
     * The chunk's AI call, retried in place per the run's AI-call retries (spec 55).
     * A final failure becomes a BatchGenerationException carrying the original as
     * previous, so the processor fails the chunk with its message.
     *
     * @param  array<int, array<string, mixed>>|null  $rows  the descriptors sent (the chunk's, less the rows the guard failed); null = all of them
     */
    private function generate(?array $rows = null): BatchResponse
    {
        $agent = $this->makeAgent();
        $rows ??= $this->rowDescriptors;

        try {
            $files = $this->rehydrateAttachments();
            $response = $this->aiRetries()->run(fn (): StructuredAgentResponse => $this->callAgent($agent, $files, $rows));
        } catch (Throwable $e) {
            // A rehydrate or AI failure fails the chunk, not the job.
            throw new BatchGenerationException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $this->markWritingStarted();

        return $this->rowDescriptors === []
            ? BatchResponse::fromUnsourcedCall($response)
            : BatchResponse::fromArray($response->toArray());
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

        $agent = $this->makeAgent();

        $response = $this->aiRetries()->run(fn (): StructuredAgentResponse => $this->callAgent($agent, $files, [$row]))->toArray();

        $this->markWritingStarted();

        return $response;
    }

    private function makeAgent(): SolarisAgent
    {
        $agent = (new SolarisAgent)->configure($this->prompt, [], $this->schemaResolver());
        $agent->withTemperature($this->config->temperature)
            ->withMaxTokens($this->config->maxTokens)
            ->withMaxSteps($this->config->maxSteps)
            ->withTopP($this->config->topP);

        if ($this->tools !== null) {
            $agent->withTools($this->tools);
        }

        return $agent;
    }

    /**
     * A row descriptor as the usage events and the failure report show it: a
     * staging descriptor's described row ({@see StagingWriter::stagedSource()}),
     * any other descriptor as is.
     *
     * @param  array<string, mixed>  $descriptor
     * @return array<string, mixed>
     */
    private function describedRow(array $descriptor): array
    {
        $described = $descriptor[StagingWriter::SOURCE] ?? null;

        return is_array($described) && is_array($described['source'] ?? null) ? $described['source'] : $descriptor;
    }

    /** The run's AI-call retries (spec 55). */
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
     * The call runs as the config's action class, or the generator for a
     * headless run ({@see AiCaller::callerFor()}).
     *
     * @param  array<int, File>  $files
     * @param  array<int, array<string, mixed>>  $rows  the chunk's row descriptors, or the one row of a per-row job
     */
    private function callAgent(SolarisAgent $agent, array $files, array $rows): StructuredAgentResponse
    {
        $config = $this->config;

        return AiCaller::call(
            fn (): StructuredAgentResponse => $agent->prompt($this->prompt, $files, $config->provider, $config->model, $config->timeout),
            $config->actionName,
            $config->actionClass,
            $config->provider,
            $config->model,
            $this->runUser(),
            null,
            new AiCallDescriptor(
                name: $config->actionName,
                rows: array_map($this->describedRow(...), $rows),
                prompt: $this->prompt,
                provider: $config->provider,
                model: $config->model,
                timeout: $config->timeout,
            ),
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
            $this->config->runData,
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
            $this->config->runData,
            $this->config->fixedAttributes,
        );
    }

    /**
     * The worker's response schema: the row properties (wrapped in the field
     * metadata envelopes when on), as-is for one call per row, else in the
     * records envelope.
     *
     * @return Closure(JsonSchemaTypeFactory): array<string, mixed>
     */
    private function schemaResolver(): Closure
    {
        $config = $this->config;
        $properties = $this->fieldMetadata()?->wrap($this->perRowSchema(...)) ?? $this->perRowSchema(...);
        $sourced = $this->rowDescriptors !== [];

        return static function (JsonSchemaTypeFactory $schema) use ($config, $properties, $sourced): array {
            if ($config->onePerCall) {
                return $properties($schema);
            }

            return (new RecordsSchemaBuilder)->buildFromProperties($schema, $properties($schema), $config->identifierKey, sourced: $sourced, extracted: $config->extract);
        };
    }

    /** The run's field metadata: the rebuilt generator's, else the config's (spec 61). */
    private function fieldMetadata(): ?FieldMetadata
    {
        return $this->rebuiltFieldMetadata === false ? $this->config->fieldMetadata : $this->rebuiltFieldMetadata;
    }

    /** What opens each returned record; null without field metadata. */
    private function fieldEnvelopes(): ?FieldEnvelopes
    {
        $metadata = $this->fieldMetadata();

        return $metadata === null ? null : FieldEnvelopes::for($metadata, $this->perRowSchema(...));
    }

    /**
     * The row properties: the resolved custom map, or the forModel() property
     * map — the whole schema of one call per row (no records/failed envelope).
     *
     * @return array<string, Type>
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
