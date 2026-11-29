<?php

namespace Statikbe\FilamentSolaris\Jobs;

use Closure;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Events\SolarisBatchProgressed;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\HandlerTerminal;
use Statikbe\FilamentSolaris\Support\Batch\RecordsSchemaBuilder;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\CompositeBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\DatabaseBatchSink;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;

/**
 * One queued chunk of a records-loop run: rebuild the agent from BatchRunConfig
 * (no closures), generate synchronously, reconcile + write through the shared
 * BatchProcessor, persist outcomes via DatabaseBatchSink. tries = 1 — createRecords
 * is not idempotent, so we never silently re-create on retry (spec 30 §7).
 *
 * A Handle run (spec 52) hands rows to the handler class through a
 * HandlerTerminal keyed on the run id; `chunkOffset` (rows before this chunk)
 * keeps its RowResult indexes run-wide across jobs.
 */
class ProcessChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * @param  array<int, array<string, mixed>>  $rowDescriptors
     * @param  array<int, array<string, mixed>>  $attachments  serialized File::toArray() payloads
     * @param  int  $chunkOffset  run-wide position of this chunk's first row (0 for a single call)
     */
    public function __construct(
        public BatchRunConfig $config,
        public string $prompt,
        public array $rowDescriptors,
        public array $attachments = [],
        public int $chunkOffset = 0,
    ) {}

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $collector = new InMemoryBatchSink;
        $sink = new CompositeBatchSink([$collector, new DatabaseBatchSink($this->config->runId)]);

        $processor = new BatchProcessor(
            $this->config->identifierKey,
            fn (array $batch): BatchResponse => $this->generate(),
            $this->terminal(),
            $sink,
        );

        if ($this->rowDescriptors === []) {
            $this->processFromScratch($processor, $sink);
        } else {
            // One job == one chunk: a batchSize >= count keeps it a single chunk.
            $processor->process($this->rowDescriptors, max(1, count($this->rowDescriptors)), $this->chunkOffset);
        }

        SolarisBatchProgressed::dispatch(
            $this->config->runId,
            $this->config->actionName,
            $collector->succeeded(),
            count($collector->failures()),
            count($collector->discarded()),
        );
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

    private function generate(): BatchResponse
    {
        if (AiGenerateActionFake::isActive()) {
            $fake = AiGenerateActionFake::getInstance();
            $raw = $fake->getResponse();
            $fake->recordCall($this->config->actionName, $raw, [], [], $this->rowDescriptors);

            if ($fake->shouldSimulateError()) {
                throw new BatchGenerationException($fake->getErrorMessage());
            }

            return BatchResponse::fromArray($raw);
        }

        $agent = (new SolarisAgent)->configure($this->prompt, [], $this->schemaResolver());
        $agent->withTemperature($this->config->temperature)
            ->withMaxTokens($this->config->maxTokens)
            ->withMaxSteps($this->config->maxSteps)
            ->withTopP($this->config->topP);

        try {
            $response = $agent->prompt($this->prompt, $this->rehydrateAttachments(), $this->config->provider, $this->config->model, $this->config->timeout);
        } catch (\Throwable $e) {
            throw new BatchGenerationException($e->getMessage());
        }

        return BatchResponse::fromArray($response->toArray());
    }

    /**
     * @return array<int, File>
     */
    private function rehydrateAttachments(): array
    {
        return array_values(array_filter(array_map(
            static fn (array $data): ?File => File::fromArray($data),
            $this->attachments,
        )));
    }

    private function terminal(): RowTerminal
    {
        $handler = $this->config->handler;

        if ($handler === null) {
            return $this->writer();
        }

        return new HandlerTerminal(
            $this->config->handlerPerChunk ? Handle::bulk($handler) : Handle::using($handler),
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
        );
    }

    /** @return Closure(JsonSchemaTypeFactory): array<string, mixed> */
    private function schemaResolver(): Closure
    {
        $config = $this->config;

        return function (JsonSchemaTypeFactory $schema) use ($config): array {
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
}
