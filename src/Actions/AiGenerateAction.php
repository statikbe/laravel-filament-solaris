<?php

namespace Statikbe\FilamentSolaris\Actions;

use Closure;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\File;
use LogicException;
use RuntimeException;
use Statikbe\FilamentSolaris\Concerns\HasGenerationOptions;
use Statikbe\FilamentSolaris\Concerns\HasQueuedExecution;
use Statikbe\FilamentSolaris\Concerns\HasUserInput;
use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchStarted;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\PerRowSource;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\SourceRows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchPromptBuilder;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CompletionHandlerRunner;
use Statikbe\FilamentSolaris\Support\Batch\RecordsSchemaBuilder;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\SolarisNotification;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Throwable;

/**
 * Form-agnostic AI action: generates structured data against a schema you
 * control (custom closure or model-derived) and hands the parsed result to
 * your {@see handleUsing()} closure — instead of writing into form fields.
 *
 * The sibling of {@see AiFormAction}: AiFormAction writes the AI output into a
 * form; AiGenerateAction gives it to you (seeders, table actions, info-gathering).
 */
class AiGenerateAction extends SolarisAction
{
    use HasGenerationOptions;
    use HasQueuedExecution;
    use HasUserInput;

    protected string|View|Closure|null $instruction = null;

    protected ?Closure $schemaResolver = null;

    /** @var class-string|null */
    protected ?string $modelClass = null;

    protected int|Closure $recordCount = 1;

    /** @var array<string> */
    protected array $onlyColumns = [];

    /** @var array<string> */
    protected array $exceptColumns = [];

    /** @var array<string, string> */
    protected array $columnHints = [];

    /** @var array<string, array<int, mixed>> */
    protected array $columnEnums = [];

    /** @var class-string<RowHandler>|Closure|null */
    protected string|Closure|null $handler = null;

    /** @var class-string<ChunkHandler>|Closure|null */
    protected string|Closure|null $chunkHandler = null;

    /** @var Builder<Model>|Collection<int, array<string, mixed>>|EloquentCollection<int, Model>|array<int, array<string, mixed>|Model>|Closure|null */
    protected Builder|Collection|EloquentCollection|array|Closure|null $source = null;

    protected ?string $writeTerminal = null;

    /** @var class-string<AfterWritten>|Closure|null */
    protected string|Closure|null $afterWritten = null;

    /** @var class-string<AfterChunkWritten>|Closure|null */
    protected string|Closure|null $afterChunkWritten = null;

    protected int $writeTerminalCount = 0;

    /** @var array<string> */
    protected array $promptContextColumns = [];

    protected int|Closure $batchSize = 10;

    protected bool $batchSizeExplicit = false;

    protected bool|Closure $onePerCall = false;

    protected ?Closure $rowAttachments = null;

    protected bool|Closure|null $tracked = null;

    /** @var array<int, class-string>|null */
    protected ?array $completionHandlers = null;

    protected bool|Closure|null $attachFailureReport = null;

    protected bool $collectResults = false;

    /** @var class-string<CompletionMessage>|Closure|null */
    protected string|Closure|null $completionMessage = null;

    protected bool|Closure $liveBatchUpdates = false;

    /** @var Closure|Sanitizer|array<int, Closure|Sanitizer>|null */
    protected Closure|Sanitizer|array|null $sanitizer = null;

    /** @var array<string, Closure|Sanitizer|array<int, Closure|Sanitizer>> */
    protected array $fieldSanitizers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->icon(FilamentSolaris::config()->getActionIcon());

        $this->schema(fn (AiGenerateAction $action): array => $action->getUserInputFormSchema());

        $this->action(function (AiGenerateAction $action, array $data = []): void {
            $action->execute($data);
        });
    }

    public function prompt(string|View|Closure $instruction): static
    {
        $this->instruction = $instruction;

        return $this;
    }

    /**
     * @param  Closure(JsonSchemaTypeFactory): array<string, Type>  $schema
     */
    public function outputSchema(Closure $schema): static
    {
        $this->schemaResolver = $schema;

        return $this;
    }

    /**
     * @param  class-string  $modelClass
     */
    public function forModel(string $modelClass): static
    {
        $this->modelClass = $modelClass;

        return $this;
    }

    public function count(int|Closure $count): static
    {
        $this->recordCount = $count;

        return $this;
    }

    /**
     * @param  array<string>  $columns
     */
    public function only(array $columns): static
    {
        $this->onlyColumns = $columns;

        return $this;
    }

    /**
     * @param  array<string>  $columns
     */
    public function except(array $columns): static
    {
        $this->exceptColumns = $columns;

        return $this;
    }

    /**
     * (forModel only) attach a free-text hint to a column — surfaces as the
     * JSON-schema `description` so the model gets editorial guidance
     * ("conversational tone", "max 160 chars", …). No-op for a column not in
     * the resolved schema.
     */
    public function columnHint(string $column, string $hint): static
    {
        $this->columnHints[$column] = $hint;

        return $this;
    }

    /**
     * (forModel only) constrain a column to a fixed set of values. Overrides
     * cast-detected enums when both apply. No-op for a column not in the schema.
     *
     * @param  array<int, mixed>  $values
     */
    public function columnEnum(string $column, array $values): static
    {
        $this->columnEnums[$column] = $values;

        return $this;
    }

    /**
     * Without ->sourceRecords(): one call, a Closure receiving `$data` (custom-schema
     * mode → raw `array`; forModel mode → a `BatchResponse` with `->records` /
     * `->failed`), `$userInput`, and Filament's standard DI.
     *
     * With ->sourceRecords(): runs once per generated row. A Closure receives
     * `$result` (the {@see RowResult}), `$output`, `$source`, `$attachments`,
     * `$userInput` or any `RowResult`-typed parameter; a class implementing
     * {@see RowHandler} also runs on the queue.
     *
     * @param  class-string<RowHandler>|Closure  $handler
     */
    public function handleUsing(string|Closure $handler): static
    {
        $this->handler = $handler;

        return $this;
    }

    /**
     * Run once per AI call (chunk) with every generated row of that call; requires
     * ->sourceRecords(). A Closure receives `$rows` (array<int, RowResult>) and
     * `$userInput`; a class implementing {@see ChunkHandler} also runs on the queue.
     *
     * @param  class-string<ChunkHandler>|Closure  $handler
     */
    public function handleChunkUsing(string|Closure $handler): static
    {
        $this->chunkHandler = $handler;

        return $this;
    }

    /**
     * @param  Builder<Model>|Collection<int, array<string, mixed>>|EloquentCollection<int, Model>|array<int, array<string, mixed>|Model>|Closure  $source
     */
    public function sourceRecords(Builder|Collection|EloquentCollection|array|Closure $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function createRecords(): static
    {
        $this->writeTerminal = RecordWriter::CREATE;
        $this->writeTerminalCount++;

        return $this;
    }

    public function updateRecords(): static
    {
        $this->writeTerminal = RecordWriter::UPDATE;
        $this->writeTerminalCount++;

        return $this;
    }

    /**
     * Run a hook after each record is written (createRecords/updateRecords only).
     * A class implementing AfterWritten (queue-safe) or a closure (inline only).
     * Class validation happens when the run builds its Create/Update destination.
     *
     * @param  class-string<AfterWritten>|Closure  $hook
     */
    public function afterWritten(string|Closure $hook): static
    {
        $this->afterWritten = $hook;

        return $this;
    }

    /**
     * Run a hook once per AI call with every row of that call that was written.
     *
     * @param  class-string<AfterChunkWritten>|Closure  $hook
     */
    public function afterChunkWritten(string|Closure $hook): static
    {
        $this->afterChunkWritten = $hook;

        return $this;
    }

    /**
     * Whitelist of column names sent into the `## Records` context block.
     * Default = all the row's attributes (auto-exclusions aside).
     *
     * @param  array<string>  $columns
     */
    public function promptContextColumns(array $columns): static
    {
        $this->promptContextColumns = $columns;

        return $this;
    }

    /**
     * Sanitize every generated string value before write-back (stored-XSS guard).
     * A closure wraps in CallableSanitizer, an array in CompositeSanitizer.
     *
     * @param  Closure|Sanitizer|array<int, Closure|Sanitizer>  $sanitizer
     */
    public function sanitize(Closure|Sanitizer|array $sanitizer): static
    {
        $this->sanitizer = $sanitizer;

        return $this;
    }

    /**
     * Per-field sanitizer override (by column name); wins over the ->sanitize() default.
     *
     * @param  Closure|Sanitizer|array<int, Closure|Sanitizer>  $sanitizer
     */
    public function sanitizeField(string $field, Closure|Sanitizer|array $sanitizer): static
    {
        $this->fieldSanitizers[$field] = $sanitizer;

        return $this;
    }

    protected function applySanitizersTo(AiGenerator $generator): void
    {
        if ($this->sanitizer !== null) {
            $generator->sanitize($this->sanitizer);
        }

        foreach ($this->fieldSanitizers as $field => $sanitizer) {
            $generator->sanitizeField($field, $sanitizer);
        }
    }

    /**
     * Set the number of source rows per AI call when the records loop fires.
     * Default 10. A value of 1 still uses the batched code path with batches of one.
     *
     * Only applies with ->sourceRecords(); it has no effect on seed-from-scratch
     * or single-call actions (use ->count() for the seed-from-scratch size).
     */
    public function batchSize(int|Closure $size): static
    {
        $this->batchSize = $size;
        $this->batchSizeExplicit = true;

        return $this;
    }

    /**
     * One AI call per source row instead of batching rows into a call: no
     * records envelope, the response schema as-is, the row's own files via
     * ->rowAttachments(). Needs ->sourceRecords(); excludes ->batchSize(). A
     * Closure is evaluated at execution with `$userInput`.
     */
    public function onePerCall(bool|Closure $condition = true): static
    {
        $this->onePerCall = $condition;

        return $this;
    }

    /**
     * The files of one row in a ->onePerCall() run, sent with that row's call
     * after the run-level ->attachments() and handed to a handler as
     * `$attachments`. Evaluated per row with Filament DI (`$source`,
     * `$userInput`); returns a File or File[]. Runs in-request (at dispatch
     * when queued), so it may be a Closure on a queued action.
     */
    public function rowAttachments(Closure $perRow): static
    {
        $this->rowAttachments = $perRow;

        return $this;
    }

    /**
     * Persist this run (a solaris_batch_runs row + its problems) and fire
     * SolarisBatchStarted/Completed. Defaults to config batch_tracking.enabled.
     */
    public function trackBatchRuns(bool|Closure $tracked = true): static
    {
        $this->tracked = $tracked;

        return $this;
    }

    /**
     * Run-completion handler(s) — one class or an ordered list. Replaces the default
     * notification handler; include it explicitly to keep notifications. Class strings
     * (not closures) so they serialize onto the queue. See spec 31.
     *
     * @param  class-string|array<int, class-string>  $handlers
     */
    public function onCompletion(string|array $handlers): static
    {
        $this->completionHandlers = is_array($handlers) ? array_values($handlers) : [$handlers];

        return $this;
    }

    /**
     * Collect one result per accepted row of a records run (spec 56): the
     * created / updated record for ->createRecords() / ->updateRecords(), the
     * return value (or returned model) for ->handleUsing() / ->handleChunkUsing().
     * Read them on the summary (`$summary->results`) or via
     * SolarisBatchRun::results(). Ignored on the single-call path.
     */
    public function collectResults(bool $collect = true): static
    {
        $this->collectResults = $collect;

        return $this;
    }

    /**
     * A custom completion-notification title (spec 56): a class implementing
     * {@see CompletionMessage} (inline and queued), or a Closure evaluated with
     * `$summary`, `$results` and `$userInput` (inline only — a queued run rejects
     * it). Returning null / '' keeps the default title. Ignored on the
     * single-call path.
     *
     * @param  class-string<CompletionMessage>|Closure  $message
     */
    public function completionMessage(string|Closure $message): static
    {
        if (is_string($message) && ! is_subclass_of($message, CompletionMessage::class)) {
            throw new InvalidArgumentException('AiGenerateAction: ->completionMessage() expects a Closure or a class implementing '.CompletionMessage::class."; got {$message}.");
        }

        $this->completionMessage = $message;

        return $this;
    }

    /**
     * Pass ->collectResults() onto the run's destination.
     *
     * @template T of Create|Update|Handle
     *
     * @param  T  $destination
     * @return T
     */
    protected function withResultCollection(Create|Update|Handle $destination): Create|Update|Handle
    {
        return $destination->collectResults($this->collectResults);
    }

    /**
     * Pass ->completionMessage() onto the run options. A class-string travels as
     * is; a Closure is wrapped for Filament DI, so on a queued run the generator's
     * closure guard rejects it.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function applyCompletionMessage(Inline|Queued $options, array $userInput): void
    {
        $message = $this->completionMessage;

        if ($message === null) {
            return;
        }

        if (is_string($message)) {
            $options->completionMessage($message);

            return;
        }

        $options->completionMessage(fn (BatchSummary $summary, array $results): mixed => $this->evaluate($message, [
            'summary' => $summary,
            'results' => $results,
            'userInput' => $userInput,
        ], [
            BatchSummary::class => $summary,
        ]));
    }

    /**
     * Per-action override for the "Download failures" actions on the completion
     * notification (default handler). Overrides config `batch_tracking.completion.failure_report`
     * for this action; pass `false` to suppress the download links even when the
     * global flag is on. Requires a tracked/queued run (the report reads persisted
     * problems).
     */
    public function withFailureReport(bool|Closure $attach = true): static
    {
        $this->attachFailureReport = $attach;

        return $this;
    }

    /**
     * Resolve whether this run attaches the failure report: per-action setting →
     * config → default true. Stashed into the run's meta at dispatch so the
     * (action-less) completion handler can honor it on the queue.
     */
    protected function resolveAttachFailureReport(): bool
    {
        if ($this->attachFailureReport !== null) {
            return (bool) $this->evaluate($this->attachFailureReport);
        }

        return FilamentSolaris::config()->shouldAttachBatchFailureReport();
    }

    /**
     * While the current user has an in-flight run of this action, reflect progress on
     * the button: disable it (re-run guard), show a progress tooltip, and self-poll
     * until the run finishes. Pairs with ->queued(). See spec 34.
     */
    public function liveBatchUpdates(bool|Closure $enabled = true): static
    {
        $this->liveBatchUpdates = $enabled;

        $this->disabled(fn (): bool => $this->activeLiveRun() !== null);

        $this->tooltip(function (): ?string {
            if (($run = $this->activeLiveRun()) === null) {
                return null;
            }

            return filament_solaris_trans('actions.batch_progress', [
                'done' => $run->succeeded + $run->failed,
                'total' => $run->total ?? '?',
                'failed' => $run->failed,
            ]);
        });

        // merge: true so we don't clobber a user-set ->extraAttributes() (and vice versa).
        $this->extraAttributes(fn (): array => $this->activeLiveRun() !== null
            ? ['wire:poll.'.FilamentSolaris::config()->getBatchLiveUpdatesPollInterval() => '']
            : [], merge: true);

        return $this;
    }

    protected function liveBatchUpdatesEnabled(): bool
    {
        return (bool) $this->evaluate($this->liveBatchUpdates);
    }

    /**
     * Latest in-flight run of this action for the current user, or null when live
     * updates are disabled / there is no in-flight run / no authenticated user.
     * Re-queried per render (no memo) so it stays fresh across wire:poll ticks.
     */
    protected function activeLiveRun(): ?SolarisBatchRun
    {
        if (! $this->liveBatchUpdatesEnabled()) {
            return null;
        }

        $userId = auth()->id();

        if ($userId === null) {
            return null;
        }

        return SolarisBatchRun::query()
            ->where('action_name', $this->getName())
            ->where('user_id', (string) $userId)
            ->where('status', BatchRunStatus::Processing)
            ->latest('started_at')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function isTracked(array $userInput): bool
    {
        if ($this->tracked === null) {
            return FilamentSolaris::config()->isBatchTrackingEnabled();
        }

        return (bool) $this->evaluate($this->tracked, ['userInput' => $userInput]);
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    public function execute(array $userInput = []): void
    {
        $this->validateConfiguration();
        $this->guardClosureArgs();

        $onePerCall = $this->resolveOnePerCall($userInput);

        if ($this->source !== null) {
            $this->executeRecordsLoop($userInput, $onePerCall);

            return;
        }

        // From-scratch create (no ->sourceRecords()): a write terminal → the
        // service seeds + writes + finalizes (inline or queued). Reached only for
        // createRecords; updateRecords always has a source (validated upstream).
        if ($this->writeTerminal !== null) {
            $this->executeFromScratchCreate($userInput);

            return;
        }

        if (AiGenerateActionFake::isActive()) {
            $this->executeFake($userInput);

            return;
        }

        $result = $this->runSingleCallViaGenerator($userInput);

        if ($result === null) {
            return;
        }

        $this->handleSingleCallResponse($result->data, $userInput);
    }

    /**
     * Pass this action's write hooks onto a Create/Update destination.
     *
     * @template T of Create|Update
     *
     * @param  T  $destination
     * @return T
     */
    protected function withWriteHooks(Create|Update $destination): Create|Update
    {
        if ($this->afterWritten !== null) {
            $destination->afterWritten($this->afterWritten);
        }

        if ($this->afterChunkWritten !== null) {
            $destination->afterChunkWritten($this->afterChunkWritten);
        }

        return $destination;
    }

    /**
     * Seed-from-scratch create via the headless service. The service throws on an
     * AI failure (wrapped as BatchGenerationException); convert it back to the
     * action's user-facing notification — translated for a real AiException, the
     * raw message for a fake-simulated error (matching the old executeFake UX).
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function executeFromScratchCreate(array $userInput): void
    {
        $generator = $this->makeFromScratchGenerator($userInput);

        if ($this->isQueued($userInput)) {
            $generator->runQueued($this->queuedRunOptions($userInput));
            $this->sendQueuedStartedNotification();

            return;
        }

        try {
            $generator->runInline($this->inlineRunOptions($userInput, tracked: false));
        } catch (BatchGenerationException $e) {
            $previous = $e->getPrevious();

            $previous instanceof AiException
                ? SolarisNotification::sendAiErrorNotification($previous)
                : Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /**
     * Translate this action's resolved from-scratch config into a headless
     * {@see AiGenerator} (createRecords, no source). Under a fake, inject the
     * canned single-call response generator.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function makeFromScratchGenerator(array $userInput): AiGenerator
    {
        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();
        $attachments = $this->resolveAttachments($userInput);

        $generator = AiGenerator::make()
            ->eventSource($this->getName(), static::class)
            ->forModel($this->modelClass)
            ->only($this->onlyColumns)
            ->except($this->exceptColumns)
            ->columnHints($this->columnHints)
            ->columnEnums($this->columnEnums)
            ->inputRows(Rows::generate($this->resolveRecordCount($userInput))->userInput($userInput))
            ->resultsTo($this->withResultCollection($this->withWriteHooks(Create::records())))
            ->prompt($this->wrapFromScratchInstruction())
            ->provider($provider, $model)
            ->timeout($this->resolveTimeout())
            ->options($this->resolveGenerationOptions())
            ->attachments($attachments)
            ->forLivewire($this->getLivewire())
            ->forUser(auth()->user());

        $this->applySanitizersTo($generator);

        if (AiGenerateActionFake::isActive()) {
            $generator->responseGenerator(
                $this->makeFromScratchFakeResponseGenerator($userInput, $attachments, $provider, $model),
            );
        }

        return $generator;
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function inlineRunOptions(array $userInput, bool $tracked): Inline
    {
        $inline = Inline::make()
            ->track($tracked && $this->isTracked($userInput))
            ->onCompletion($this->resolveCompletionHandlers())
            ->failureReport($this->resolveAttachFailureReport());

        $this->applyRetries($inline, $userInput);
        $this->applyCompletionMessage($inline, $userInput);

        return $inline;
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function queuedRunOptions(array $userInput = []): Queued
    {
        $queued = $this->applyQueueOptions(
            Queued::make()
                ->onCompletion($this->resolveCompletionHandlers())
                ->failureReport($this->resolveAttachFailureReport()),
            $userInput,
        );

        $this->applyRetries($queued, $userInput);
        $this->applyCompletionMessage($queued, $userInput);

        return $queued;
    }

    /**
     * Pre-wrap a Filament-DI instruction closure into the plain `fn($userInput)`
     * shape {@see BatchPromptBuilder::fromScratch()} expects (string/View pass
     * through), so the service stays Filament-free.
     */
    protected function wrapFromScratchInstruction(): string|View|Closure
    {
        $instruction = $this->instruction;

        if ($instruction instanceof Closure) {
            $closure = $instruction;

            return fn (array $userInput): mixed => $this->evaluate($closure, ['userInput' => $userInput]);
        }

        return $instruction ?? '';
    }

    /**
     * Fake single-call response generator injected into the from-scratch
     * {@see AiGenerator} under a fake: replay the canned response, record the call,
     * fire the fake events — throwing BatchGenerationException on a simulated error.
     *
     * @param  array<string, mixed>  $userInput
     * @param  array<int, File>  $attachments
     * @return Closure(array<int, array<string, mixed>|Model>): BatchResponse
     */
    protected function makeFromScratchFakeResponseGenerator(array $userInput, array $attachments, mixed $provider, ?string $model): Closure
    {
        return function (array $batch) use ($userInput, $attachments, $provider, $model): BatchResponse {
            $fake = AiGenerateActionFake::getInstance();
            $rawResponse = $this->nextFakeResponse($userInput, $attachments, [], $provider, $model, batched: true);

            if ($fake->shouldSimulateError()) {
                $this->dispatchFakeResponseFailed($fake->getErrorMessage(), $provider, $model);

                throw new BatchGenerationException($fake->getErrorMessage());
            }

            $this->dispatchFakeResponseReceived($provider, $model);

            return BatchResponse::fromArray($rawResponse);
        };
    }

    /**
     * Resolve the single-call configuration and run it through the headless
     * AiGenerator. Returns null (after sending the error notification) when the
     * call fails, so the caller can short-circuit — mirroring the previous
     * executeAiCall() contract.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function runSingleCallViaGenerator(array $userInput): ?GenerationResult
    {
        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();

        $generator = AiGenerator::make()
            ->prompt($this->resolveInstruction($userInput))
            ->schema($this->resolveSchemaResolver())
            ->provider($provider, $model)
            ->timeout($this->resolveTimeout())
            ->options($this->resolveGenerationOptions())
            ->attachments($this->resolveAttachments($userInput))
            ->eventSource($this->getName(), static::class)
            ->forLivewire($this->getLivewire())
            ->forUser(auth()->user());

        try {
            return $generator->runInline();
        } catch (AiException $e) {
            SolarisNotification::sendAiErrorNotification($e);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function executeFake(array $userInput = []): void
    {
        $fake = AiGenerateActionFake::getInstance();
        $data = $fake->getResponse();
        $attachments = $this->resolveAttachments($userInput);
        $fake->recordCall($this->getName(), $data, $userInput, $attachments);

        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();

        if ($fake->shouldSimulateError()) {
            $this->dispatchFakeResponseFailed($fake->getErrorMessage(), $provider, $model);
            Notification::make()->title($fake->getErrorMessage())->danger()->send();

            return;
        }

        $this->dispatchFakeResponseReceived($provider, $model);
        $this->handleSingleCallResponse($data, $userInput);
    }

    /**
     * Handle the response from a single (non-loop) AI call. In forModel mode the
     * payload is parsed as a BatchResponse for unified handling; failures are
     * surfaced via the batch summary. In custom-outputSchema mode the raw assoc
     * array is handed to the user handler unchanged.
     *
     * @param  array<string, mixed>  $responseData
     * @param  array<string, mixed>  $userInput
     */
    protected function handleSingleCallResponse(array $responseData, array $userInput = []): void
    {
        try {
            if ($this->modelClass !== null) {
                // forModel handler mode: hand over a BatchResponse with the
                // synthetic identifier key stripped from each record, so handlers
                // never see the echoed _index / primary key. (Write terminals never
                // reach here — createRecords routes through the service.)
                $batchResponse = BatchResponse::fromArray($responseData);
                $this->runHandler($this->stripIdentifierKey($batchResponse, $this->resolveIdentifierKey()), $userInput);

                return;
            }

            // custom outputSchema mode: raw assoc, unchanged.
            $this->runHandler($responseData, $userInput);
        } catch (Throwable $e) {
            report($e);
            Notification::make()
                ->title(filament_solaris_trans('notifications.handler_error'))
                ->danger()
                ->send();
        }
    }

    /**
     * Invoke the user handler with the resolved payload, recording the exact
     * value it received on the fake (so assertHandledWith reflects reality).
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function runHandler(mixed $payload, array $userInput): void
    {
        if (AiGenerateActionFake::isActive()) {
            AiGenerateActionFake::getInstance()->recordHandlerCall($payload);
        }

        // validateConfiguration() rejects a class-string handler without a source.
        assert($this->handler instanceof Closure);

        $this->evaluate($this->handler, [
            'data' => $payload,
            'userInput' => $userInput,
        ]);
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function resolveInstruction(array $userInput = []): string
    {
        $instruction = $this->instruction;

        if ($instruction instanceof Closure) {
            $instruction = $this->evaluate($instruction, ['userInput' => $userInput]);
        }

        if ($instruction instanceof View) {
            $instruction = $instruction->render();
        }

        $instruction = (string) $instruction;

        if ($this->modelClass !== null) {
            $count = (int) $this->evaluate($this->recordCount, ['userInput' => $userInput]);
            $instruction = trim($instruction."\n\nGenerate {$count} records.");
        }

        $instruction = $this->appendUserContext($instruction, $userInput);

        if ($this->modelClass !== null) {
            $instruction = $this->appendSingleCallInstructions($instruction);
        }

        return $instruction;
    }

    /**
     * Append a `## User context` JSON block to the instruction when the
     * user-input modal yielded any filled values. No-op for empty input.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function appendUserContext(string $instruction, array $userInput): string
    {
        return BatchPromptBuilder::appendUserContext($instruction, $userInput);
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function resolveRecordCount(array $userInput): int
    {
        $count = (int) $this->evaluate($this->recordCount, ['userInput' => $userInput]);

        if ($count <= 0) {
            throw new RuntimeException('AiGenerateAction ->count() must resolve to a positive integer; got '.$count.'.');
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function resolveBatchSize(array $userInput): int
    {
        $size = $this->batchSize instanceof Closure
            ? $this->evaluate($this->batchSize, ['userInput' => $userInput])
            : $this->batchSize;

        $size = (int) $size;

        if ($size <= 0) {
            throw new RuntimeException('AiGenerateAction ->batchSize() must resolve to a positive integer; got '.$size.'.');
        }

        return $size;
    }

    /**
     * Resolve the (possibly closure-gated) ->onePerCall() flag with `$userInput`
     * and enforce its rules on the resolved value.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function resolveOnePerCall(array $userInput): bool
    {
        $onePerCall = $this->onePerCall instanceof Closure
            ? (bool) $this->evaluate($this->onePerCall, ['userInput' => $userInput])
            : $this->onePerCall;

        if (! $onePerCall) {
            return false;
        }

        if ($this->batchSizeExplicit) {
            throw new RuntimeException('AiGenerateAction ->onePerCall() and ->batchSize() are mutually exclusive.');
        }

        if ($this->source === null) {
            throw new RuntimeException('AiGenerateAction ->onePerCall() needs ->sourceRecords().');
        }

        return true;
    }

    /**
     * @return Closure(JsonSchemaTypeFactory): array<string, Type>
     */
    protected function resolveSchemaResolver(): Closure
    {
        if ($this->schemaResolver !== null) {
            return $this->schemaResolver;
        }

        // validateConfiguration() guarantees a model when no outputSchema is set.
        assert($this->modelClass !== null);

        $identifierKey = $this->resolveIdentifierKey();
        $modelClass = $this->modelClass;

        return fn (JsonSchemaTypeFactory $schema): array => (new RecordsSchemaBuilder)->build(
            $schema,
            $modelClass,
            $identifierKey,
            $this->onlyColumns,
            $this->exceptColumns,
            $this->columnHints,
            $this->columnEnums,
        );
    }

    /**
     * Identifier key for the records-loop and single-call createRecords paths.
     * - updateRecords: the model's primary key column name (validated upstream that source rows are Models).
     * - createRecords (with or without source): `_index`.
     */
    protected function resolveIdentifierKey(): string
    {
        if ($this->writeTerminal === RecordWriter::UPDATE) {
            assert($this->modelClass !== null);

            return (new ($this->modelClass)())->getKeyName();
        }

        return '_index';
    }

    private function validateConfiguration(): void
    {
        $hasSchema = $this->schemaResolver !== null;
        $hasModel = $this->modelClass !== null;

        if ($hasSchema && $hasModel) {
            throw new RuntimeException('AiGenerateAction: use either ->outputSchema() or ->forModel(), not both.');
        }

        if (! $hasSchema && ! $hasModel) {
            throw new RuntimeException('AiGenerateAction requires a schema source: ->outputSchema() or ->forModel().');
        }

        // Terminals are mutually exclusive: exactly one must be configured.
        $terminalCount = $this->writeTerminalCount
            + ($this->handler !== null ? 1 : 0)
            + ($this->chunkHandler !== null ? 1 : 0);

        if ($terminalCount === 0) {
            throw new RuntimeException('AiGenerateAction requires a terminal: ->handleUsing(), ->handleChunkUsing(), ->createRecords(), or ->updateRecords().');
        }

        if ($terminalCount > 1) {
            throw new RuntimeException('AiGenerateAction terminals are mutually exclusive: pick one of ->handleUsing(), ->handleChunkUsing(), ->createRecords(), ->updateRecords().');
        }

        // A single call (no source) hands `$data` to a Closure; class row handlers
        // and chunk handlers only exist on the records loop.
        if (is_string($this->handler) && $this->source === null) {
            throw new RuntimeException('AiGenerateAction ->handleUsing(class-string) needs ->sourceRecords(); a single call takes a Closure.');
        }

        if ($this->chunkHandler !== null && $this->source === null) {
            throw new RuntimeException('AiGenerateAction ->handleChunkUsing() needs ->sourceRecords().');
        }

        // createRecords/updateRecords need forModel (no custom schema for write-back).
        if ($this->writeTerminal !== null && ! $hasModel) {
            throw new RuntimeException('AiGenerateAction ->createRecords()/->updateRecords() require ->forModel().');
        }

        // updateRecords needs a source — without records() there is nothing to update.
        if ($this->writeTerminal === RecordWriter::UPDATE && $this->source === null) {
            throw new RuntimeException('AiGenerateAction ->updateRecords() requires ->sourceRecords() — without a source there is nothing to update.');
        }

        // count() drives the seed-from-scratch array size; with a real source,
        // the source defines the iteration count, so count() is meaningless.
        // recordCount defaults to 1; treat any non-1 with source set as misuse.
        if ($this->source !== null && (int) $this->evaluate($this->recordCount) !== 1) {
            throw new RuntimeException('AiGenerateAction ->count() is incompatible with ->sourceRecords() — the source defines how many rows to process.');
        }

        // A closure-gated ->onePerCall() that resolves false simply leaves the files unused.
        if ($this->rowAttachments !== null && $this->onePerCall === false) {
            throw new RuntimeException('AiGenerateAction ->rowAttachments() needs ->onePerCall().');
        }

        if (($this->afterWritten !== null || $this->afterChunkWritten !== null) && $this->writeTerminal === null) {
            throw new RuntimeException('AiGenerateAction ->afterWritten()/->afterChunkWritten() require ->createRecords() or ->updateRecords().');
        }

        // Queued guards — only validate when the flag is statically true.
        // A Closure-gated queued flag is deferred to execution time.
        $queued = $this->queued === true;

        // A handler run with a source queues (the generator's runQueued() rejects a
        // closure handler); only the single-call handler cannot be queued.
        if ($queued && $this->writeTerminal === null && $this->source === null) {
            throw new RuntimeException('AiGenerateAction ->queued() requires ->sourceRecords() with a handler, or ->createRecords() / ->updateRecords(); a single-call handler cannot be queued.');
        }
    }

    /**
     * Throws if any dev-supplied closure declares `$row` (singular).
     * Spec 27 removed the per-row code path; closures now always receive `$rows` (plural).
     */
    protected function guardClosureArgs(): void
    {
        // ->rowAttachments() runs per source row (Filament DI: $source, $userInput),
        // so the spec 27 "declare $rows" advice does not apply to it.
        if ($this->rowAttachments !== null && self::declaresRowParam($this->rowAttachments)) {
            throw new LogicException('AiGenerateAction ->rowAttachments() closures receive $source (the source row) and $userInput, not $row.');
        }

        $closures = array_filter([
            $this->instruction instanceof Closure ? $this->instruction : null,
            $this->handler instanceof Closure ? $this->handler : null,
            $this->chunkHandler instanceof Closure ? $this->chunkHandler : null,
            $this->source instanceof Closure ? $this->source : null,
        ]);

        foreach ($closures as $closure) {
            if (self::declaresRowParam($closure)) {
                throw new LogicException(
                    'AiGenerateAction closures must declare `$rows` (plural), not `$row`. '.
                    'The single-row code path was removed in spec 27; even at batchSize=1, '.
                    'closures receive a batch (array of rows). See documentation/ai-generate-action.md#batching.'
                );
            }
        }
    }

    private static function declaresRowParam(Closure $closure): bool
    {
        foreach ((new \ReflectionFunction($closure))->getParameters() as $param) {
            if ($param->getName() === 'row') {
                return true;
            }
        }

        return false;
    }

    /**
     * Preview/conversational are unsupported — unreachable guards required by SolarisAction.
     *
     * @param  array<string, mixed>  $data
     */
    public function acceptPreview(array $data): void
    {
        throw new LogicException('AiGenerateAction does not support the preview modal.');
    }

    /**
     * @param  array<string, mixed>  $turnAttachments
     */
    public function refine(string $message, array $turnAttachments = []): void
    {
        throw new LogicException('AiGenerateAction does not support conversational refinement.');
    }

    // ── Records loop ─────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function executeRecordsLoop(array $userInput = [], bool $onePerCall = false): void
    {
        $generator = $this->makeBatchGenerator($userInput, $onePerCall);

        if ($this->isQueued($userInput)) {
            $run = $generator->runQueued($this->queuedRunOptions($userInput));

            // Every row failed at dispatch: the run was finalised on the spot and its
            // completion notification already went out — "started" would come after it.
            if ($run->status === BatchRunStatus::Processing) {
                $this->sendQueuedStartedNotification();
            }

            return;
        }

        $generator->runInline($this->inlineRunOptions($userInput, tracked: true));
    }

    /**
     * Translate this action's resolved batch config into a headless
     * {@see AiGenerator}. Under a fake, inject the canned per-batch response
     * generator; otherwise the service makes the real agent call itself.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function makeBatchGenerator(array $userInput, bool $onePerCall = false): AiGenerator
    {
        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();
        $attachments = $this->resolveAttachments($userInput);

        $generator = AiGenerator::make()
            ->eventSource($this->getName(), static::class)
            ->only($this->onlyColumns)
            ->except($this->exceptColumns)
            ->columnHints($this->columnHints)
            ->columnEnums($this->columnEnums)
            ->inputRows($this->makeSourceRows($userInput, $onePerCall))
            ->resultsTo($this->withResultCollection($this->resolveBatchDestination($userInput)))
            ->prompt($this->wrapBatchInstruction())
            ->provider($provider, $model)
            ->timeout($this->resolveTimeout())
            ->options($this->resolveGenerationOptions())
            ->attachments($attachments)
            ->forLivewire($this->getLivewire())
            ->forUser(auth()->user());

        // Write terminals always have a model; a handler run may use ->outputSchema().
        if ($this->modelClass !== null) {
            $generator->forModel($this->modelClass);
        } else {
            $generator->schema($this->resolveSchemaResolver());
        }

        $this->applySanitizersTo($generator);

        if (AiGenerateActionFake::isActive()) {
            $onePerCall
                ? $generator->rowResponseGenerator($this->makeFakeRowResponseGenerator($userInput, $provider, $model))
                : $generator->responseGenerator($this->makeFakeResponseGenerator($userInput, $attachments, $provider, $model));
        }

        return $generator;
    }

    /**
     * The records-loop input: batched rows (->batchSize() per call), or one call
     * per row with the ->rowAttachments() closure wrapped for Filament DI.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function makeSourceRows(array $userInput, bool $onePerCall): SourceRows|PerRowSource
    {
        $rows = Rows::from($this->resolveRecordsSource($userInput))
            ->context($this->promptContextColumns)
            ->userInput($userInput);

        if (! $onePerCall) {
            return $rows->perCall($this->resolveBatchSize($userInput));
        }

        $perRow = $rows->onePerCall();

        if ($this->rowAttachments !== null) {
            $resolver = $this->rowAttachments;

            $perRow->attachments(fn (array|Model $row): mixed => $this->evaluate($resolver, [
                'source' => $row,
                'userInput' => $userInput,
            ]));
        }

        return $perRow;
    }

    /**
     * The records-loop destination: a Handle for a per-row / per-chunk handler,
     * else the Create/Update write terminal carrying this action's write hooks.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function resolveBatchDestination(array $userInput): Create|Update|Handle
    {
        if ($this->handler !== null) {
            return $this->applyHandlerRetries(Handle::using($this->wrapRowHandler($this->handler)));
        }

        if ($this->chunkHandler !== null) {
            return $this->applyHandlerRetries(Handle::bulk($this->wrapChunkHandler($this->chunkHandler, $userInput)));
        }

        return $this->withWriteHooks($this->writeTerminal === RecordWriter::UPDATE ? Update::records() : Create::records());
    }

    /**
     * Wrap a per-row handler Closure so it is evaluated with Filament DI (named
     * `$result`, `$output`, `$source`, `$attachments`, `$userInput`; typed
     * RowResult) and recorded on the fake. A class-string passes through so it
     * can travel to the queue worker.
     *
     * @param  class-string<RowHandler>|Closure  $handler
     * @return class-string<RowHandler>|Closure(RowResult): mixed
     */
    protected function wrapRowHandler(string|Closure $handler): string|Closure
    {
        if (is_string($handler)) {
            return $handler;
        }

        return function (RowResult $result) use ($handler): mixed {
            if (AiGenerateActionFake::isActive()) {
                AiGenerateActionFake::getInstance()->recordHandlerCall($result);
            }

            return $this->evaluate($handler, [
                'result' => $result,
                'output' => $result->output,
                'source' => $result->source,
                'attachments' => $result->attachments,
                'userInput' => $result->userInput,
            ], [
                RowResult::class => $result,
            ]);
        };
    }

    /**
     * Wrap a per-chunk handler Closure so it is evaluated with Filament DI
     * (`$rows`, `$userInput`) and recorded on the fake. A class-string passes
     * through so it can travel to the queue worker.
     *
     * @param  class-string<ChunkHandler>|Closure  $handler
     * @param  array<string, mixed>  $userInput
     * @return class-string<ChunkHandler>|Closure(array<int, RowResult>): mixed
     */
    protected function wrapChunkHandler(string|Closure $handler, array $userInput): string|Closure
    {
        if (is_string($handler)) {
            return $handler;
        }

        return function (array $rows) use ($handler, $userInput): mixed {
            if (AiGenerateActionFake::isActive()) {
                AiGenerateActionFake::getInstance()->recordHandlerCall($rows);
            }

            return $this->evaluate($handler, [
                'rows' => $rows,
                'userInput' => $userInput,
            ]);
        };
    }

    /**
     * Pre-wrap a Filament-DI instruction closure into the plain
     * `fn($rows, $userInput)` shape {@see BatchPromptBuilder} expects (string/View
     * pass through unchanged), so the service stays Filament-free.
     */
    protected function wrapBatchInstruction(): string|View|Closure
    {
        $instruction = $this->instruction;

        if ($instruction instanceof Closure) {
            $closure = $instruction;

            return fn (array $rows, array $userInput): mixed => $this->evaluate($closure, [
                'rows' => $rows,
                'userInput' => $userInput,
            ]);
        }

        return $instruction ?? '';
    }

    /**
     * @return array<int, class-string>
     */
    protected function resolveCompletionHandlers(): array
    {
        return CompletionHandlerRunner::resolve($this->completionHandlers);
    }

    /**
     * Fake per-batch response generator injected into the {@see AiGenerator} under
     * a fake: replay the canned response, record the call, and fire the fake
     * events — throwing BatchGenerationException so the processor marks the batch
     * failed. The real path lives in AiGenerator. Still builds the instruction so
     * prompt-closure errors surface under the fake.
     *
     * @param  array<string, mixed>  $userInput
     * @param  array<int, File>  $attachments
     * @return Closure(array<int, array<string, mixed>|Model>): BatchResponse
     */
    protected function makeFakeResponseGenerator(array $userInput, array $attachments, mixed $provider, ?string $model): Closure
    {
        return function (array $batch) use ($userInput, $attachments, $provider, $model): BatchResponse {
            // Resolve the instruction so prompt-closure errors still surface under the fake.
            $this->buildBatchInstruction($batch, $userInput);

            $fake = AiGenerateActionFake::getInstance();
            [, $rows] = $this->enrichBatchWithIdentifier($batch);
            $rawResponse = $this->nextFakeResponse($userInput, $attachments, $rows, $provider, $model, batched: true);

            if ($fake->shouldSimulateError()) {
                $this->dispatchFakeResponseFailed($fake->getErrorMessage(), $provider, $model);

                throw new BatchGenerationException($fake->getErrorMessage());
            }

            $this->dispatchFakeResponseReceived($provider, $model);

            return BatchResponse::fromArray($rawResponse);
        };
    }

    /**
     * Fake one-call-per-row generator injected under a fake: each canned
     * response is the single object for one row. Records the call with the
     * call's files (run-level + row) and the row; a simulated error throws so
     * the row fails with `AI call error:`.
     *
     * @param  array<string, mixed>  $userInput
     * @return Closure(string, array<int, File>, array<string, mixed>|Model): array<string, mixed>
     */
    protected function makeFakeRowResponseGenerator(array $userInput, mixed $provider, ?string $model): Closure
    {
        return function (string $prompt, array $files, array|Model $row) use ($userInput, $provider, $model): array {
            $fake = AiGenerateActionFake::getInstance();
            $rawResponse = $this->nextFakeResponse($userInput, $files, [$row], $provider, $model, batched: false);

            if ($fake->shouldSimulateError()) {
                $this->dispatchFakeResponseFailed($fake->getErrorMessage(), $provider, $model);

                throw new RuntimeException($fake->getErrorMessage());
            }

            $this->dispatchFakeResponseReceived($provider, $model);

            return $rawResponse;
        };
    }

    /**
     * Consume and record one faked AI call. A Throwable fakeEach() entry fires
     * the fake failed event and is thrown for this call — wrapped as a
     * BatchGenerationException (original as previous) for a batched or
     * from-scratch call, so the chunk fails and AI-call retries see the cause.
     *
     * @param  array<string, mixed>  $userInput
     * @param  array<int, File>  $attachments
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @return array<string, mixed>
     */
    protected function nextFakeResponse(array $userInput, array $attachments, array $batch, mixed $provider, ?string $model, bool $batched): array
    {
        $fake = AiGenerateActionFake::getInstance();
        $response = $fake->nextResponse();

        $fake->recordCall($this->getName(), $response instanceof Throwable ? [] : $response, $userInput, $attachments, $batch);

        if (! $response instanceof Throwable) {
            return $response;
        }

        $this->dispatchResponseFailed(
            $response instanceof AiException ? $response : new AiException($response->getMessage(), (int) $response->getCode(), $response),
            $provider,
            $model,
            0,
        );

        throw $batched
            ? new BatchGenerationException($response->getMessage(), (int) $response->getCode(), $response)
            : $response;
    }

    /**
     * @param  array<string, mixed>  $userInput
     * @return iterable<int, array<string, mixed>|Model>
     */
    protected function resolveRecordsSource(array $userInput = []): iterable
    {
        $source = $this->source instanceof Closure
            ? $this->evaluate($this->source, ['userInput' => $userInput])
            : $this->source;

        if ($source instanceof Builder) {
            return $source->get();
        }

        if ($source instanceof EloquentCollection || $source instanceof Collection) {
            return $source;
        }

        if (is_array($source)) {
            return $source;
        }

        throw new RuntimeException('AiGenerateAction ->sourceRecords() must yield a Builder, Collection, or array; got '.get_debug_type($source));
    }

    /**
     * Copy of a BatchResponse with the synthetic identifier key removed from
     * every record — so single-call handler-mode consumers never receive the
     * echoed `_index` / primary key in their `$data->records`.
     */
    protected function stripIdentifierKey(BatchResponse $response, string $identifierKey): BatchResponse
    {
        $records = array_map(static function (array $record) use ($identifierKey): array {
            unset($record[$identifierKey]);

            return $record;
        }, $response->records);

        return new BatchResponse($records, $response->failed);
    }

    protected function makeBatchPromptBuilder(): BatchPromptBuilder
    {
        return new BatchPromptBuilder($this->resolveIdentifierKey(), $this->promptContextColumns);
    }

    /**
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @return array{0: string, 1: array<int, array<string, mixed>>}
     */
    protected function enrichBatchWithIdentifier(array $batch): array
    {
        return $this->makeBatchPromptBuilder()->enrich($batch);
    }

    /**
     * Pre-wrap a Filament-DI instruction closure into the plain
     * `fn($rows, $userInput)` shape {@see BatchPromptBuilder} expects, so prompt
     * assembly stays Filament-free while the action keeps closure DI.
     *
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @param  array<string, mixed>  $userInput
     */
    protected function buildBatchInstruction(array $batch, array $userInput): string
    {
        $instruction = $this->instruction;

        if ($instruction instanceof Closure) {
            $closure = $instruction;
            $instruction = fn (array $rows, array $userInput): mixed => $this->evaluate($closure, [
                'rows' => $rows,
                'userInput' => $userInput,
            ]);
        }

        return $this->makeBatchPromptBuilder()->build($instruction, $batch, $userInput);
    }

    protected function appendSingleCallInstructions(string $instruction): string
    {
        $boilerplate = <<<'TXT'
## Instructions
Return generated records in the `records` array.
For any input you cannot process (e.g., malformed line, ambiguous source data), add an entry to `failed` with an `identifier` describing the failed input (line number, source excerpt) and a short `reason`.
TXT;

        return trim($instruction)."\n\n".$boilerplate;
    }

    // ── Testing ──────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $response
     */
    public static function fake(array $response = []): AiGenerateActionFake
    {
        return AiGenerateActionFake::activate($response);
    }

    /**
     * One canned response per AI call; a Throwable entry is thrown for its call.
     *
     * @param  array<int, array<string, mixed>|Throwable>  $responses
     */
    public static function fakeEach(array $responses): AiGenerateActionFake
    {
        return AiGenerateActionFake::fakeEach($responses);
    }

    public static function fakeError(string $message = 'AI service error'): AiGenerateActionFake
    {
        return AiGenerateActionFake::activateError($message);
    }

    public static function assertCalled(): void
    {
        AiGenerateActionFake::getInstance()->assertCalled();
    }

    public static function assertCalledTimes(int $count): void
    {
        AiGenerateActionFake::getInstance()->assertCalledTimes($count);
    }

    public static function assertNotCalled(): void
    {
        AiGenerateActionFake::getInstance()->assertNotCalled();
    }

    public static function assertHandledWith(Closure $callback): void
    {
        AiGenerateActionFake::getInstance()->assertHandledWith($callback);
    }

    public static function assertRowsHandled(Closure $callback): void
    {
        AiGenerateActionFake::getInstance()->assertRowsHandled($callback);
    }

    public static function assertCalledWithUserInput(Closure $callback): void
    {
        AiGenerateActionFake::getInstance()->assertCalledWithUserInput($callback);
    }

    public static function assertCalledWithAttachments(Closure $callback): void
    {
        AiGenerateActionFake::getInstance()->assertCalledWithAttachments($callback);
    }

    public static function assertCalledWithBatch(Closure $callback): void
    {
        AiGenerateActionFake::getInstance()->assertCalledWithBatch($callback);
    }
}
