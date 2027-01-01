<?php

namespace Statikbe\FilamentSolaris\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\File;
use Laravel\Ai\Prompts\AgentPrompt;
use LogicException;
use RuntimeException;
use Statikbe\FilamentSolaris\Concerns\HasDefaultUserInput;
use Statikbe\FilamentSolaris\Concerns\HasFieldMetadata;
use Statikbe\FilamentSolaris\Concerns\HasGenerationOptions;
use Statikbe\FilamentSolaris\Concerns\HasQueuedExecution;
use Statikbe\FilamentSolaris\Concerns\HasUserInput;
use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;
use Statikbe\FilamentSolaris\Events\SolarisBatchStarted;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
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
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Prompts\Presets\Preset;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchPromptBuilder;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\CompletionHandlerRunner;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Statikbe\FilamentSolaris\Support\HandlerInvocations;
use Statikbe\FilamentSolaris\Support\PromptCallSettings;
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
    use HasDefaultUserInput, HasUserInput {
        HasDefaultUserInput::getDefaultUserInputFromBuilder insteadof HasUserInput;
    }
    use HasFieldMetadata;
    use HasGenerationOptions;
    use HasQueuedExecution;

    protected string|View|Closure|null $instruction = null;

    /** Set by {@see Preset()}; then there is no {@see $instruction}. */
    protected ?Preset $promptBuilder = null;

    protected ?Closure $schemaResolver = null;

    /** @var class-string|null */
    protected ?string $modelClass = null;

    protected int|Closure $recordCount = 1;

    protected bool $recordCountExplicit = false;

    protected bool|Closure $extract = false;

    /** @var array<string> */
    protected array $onlyColumns = [];

    /** @var array<string> */
    protected array $exceptColumns = [];

    /** @var array<string, string> */
    protected array $columnHints = [];

    /** @var array<string, array<int, mixed>> */
    protected array $columnEnums = [];

    /** @var class-string<RowHandler>|class-string<ChunkHandler>|Closure|null */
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

    /** @var array<string, mixed>|Closure */
    protected array|Closure $runData = [];

    /** @var array<string, mixed>|Closure */
    protected array|Closure $fixedAttributes = [];

    /** @var array<string, string>|Closure */
    protected array|Closure $fieldLabels = [];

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

    /** The nested action that shows a ->withPreview() run's review overlay (spec 59). */
    public const REVIEW_ACTION = 'solarisReview';

    /** The overlay's close button (nested in the overlay): asks first while the run is still Staged. */
    public const CLOSE_REVIEW_ACTION = 'solarisCloseReview';

    /** "Discard review" in the close confirmation (nested in the close action). */
    public const DISCARD_ON_CLOSE_ACTION = 'solarisDiscardReview';

    /** The step before a new run that lists the user's unfinished reviews of this action on this page. */
    public const RESUME_ACTION = 'solarisUnfinishedReviews';

    /** "Resume" on one run of the unfinished reviews step (nested in it, `runId` argument). */
    public const RESUME_RUN_ACTION = 'solarisResumeReview';

    /** "Discard" on one run of the unfinished reviews step (nested in it, `runId` argument). */
    public const DISCARD_RUN_ACTION = 'solarisDiscardUnfinished';

    /** Unfinished reviews listed in the step; the rest are counted. */
    public const UNFINISHED_REVIEWS_SHOWN = 5;

    /** Set on this action's arguments while the step is shown, so the action keeps its place under it. */
    protected const RESUME_STEP_ARGUMENT = 'solarisResumeStep';

    protected bool $previewSlideOver = false;

    /** @var class-string<StagedRunConfigurator>|null */
    protected ?string $reviewConfigurator = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->icon(SolarisIcon::ActionAi->resolve());

        $this->schema(fn (AiGenerateAction $action): array => $action->getUserInputFormSchema());

        $this->action(function (AiGenerateAction $action, array $data = []): void {
            $action->execute($data);
        });

        // Registered only with ->withPreview(), so the review actions cannot be mounted on another action.
        $this->registerModalActions([
            fn (AiGenerateAction $action): array => $action->shouldPreview()
                ? [$action->makeReviewAction(), $action->makeUnfinishedReviewsAction()]
                : [],
        ]);
    }

    /**
     * With ->withPreview(), a user who has unfinished reviews of this action on
     * this page first gets the unfinished reviews step, mounted on top of this
     * action before its form is shown (or before it stages, without a form).
     *
     * @param  array<string, mixed>  $parameters
     */
    public function mount(array $parameters): mixed
    {
        $result = parent::mount($parameters);

        if ($this->shouldPreview() && $this->reviewableUnfinishedReviews()->isNotEmpty()) {
            $livewire = $this->getLivewire();

            // Keeps this action on the stack under the step, also when it has no form.
            $livewire->mergeMountedActionArguments([self::RESUME_STEP_ARGUMENT => true]);
            $livewire->mountAction(self::RESUME_ACTION);
        }

        return $result;
    }

    /**
     * An action without a form has no modal and would run as soon as it is
     * mounted: while the unfinished reviews step is shown, it waits under it.
     */
    public function hasModal(): ?bool
    {
        return ($this->getArguments()[self::RESUME_STEP_ARGUMENT] ?? false) === true ? true : parent::hasModal();
    }

    public function prompt(string|View|Closure $instruction): static
    {
        $this->instruction = $instruction;
        $this->promptBuilder = null;

        return $this;
    }

    /**
     * Use a preset for the instruction (spec 75), instead of {@see prompt()}: the
     * last one set wins. The records and the user input are added to it.
     */
    public function preset(Preset $preset): static
    {
        $this->promptBuilder = $preset;
        $this->instruction = null;

        return $this;
    }

    protected function promptCallSettings(): PromptCallSettings
    {
        return $this->promptBuilder?->callSettings() ?? new PromptCallSettings;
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
        $this->recordCountExplicit = true;

        return $this;
    }

    /**
     * (forModel only) read every record in the input — an attachment, or text in
     * the prompt — when only the input knows how many there are. Without it the
     * AI is asked for ->count() new records.
     */
    public function extract(bool|Closure $condition = true): static
    {
        $this->extract = $condition;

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
     * Without ->sourceRecords(): one call. Custom-schema mode → a Closure receiving
     * the raw `array $data`, `$userInput` and Filament's standard DI. forModel mode →
     * every generated row at once as `array<int, RowResult>` — a Closure gets it as
     * `$data` (or `$rows`) with `$userInput`; a class implementing
     * {@see ChunkHandler} also runs on the queue.
     *
     * With ->sourceRecords(): runs once per generated row. A Closure receives
     * `$result` (the {@see RowResult}), `$output`, `$source`, `$attachments`,
     * `$userInput` or any `RowResult`-typed parameter; a class implementing
     * {@see RowHandler} also runs on the queue.
     *
     * @param  class-string<RowHandler>|class-string<ChunkHandler>|Closure  $handler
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
     * Your own values for every created record, such as the foreign key of the
     * record the action is mounted on (spec 70); needs ->createRecords(). The AI
     * is not asked for these columns, and your value is saved even when it is not
     * fillable. A closure gets Filament's injection plus `$userInput`; it runs
     * once, when the run starts, and an approved review writes those values.
     *
     * @param  array<string, mixed>|Closure  $attributes  see {@see Create::fixedAttributes()}
     */
    public function fixedAttributes(array|Closure $attributes): static
    {
        $this->fixedAttributes = $attributes;

        return $this;
    }

    /**
     * Data for your own code (spec 70): handlers, write hooks and completion
     * handlers read it from `runData`; the AI and prompt closures never see it.
     * A closure gets Filament's injection plus `$userInput`; it runs once, when
     * the run starts, and is stored with it. Stored readable: ids, no secrets.
     *
     * @param  array<string, mixed>|Closure  $data  see {@see AiGenerator::runData()}
     */
    public function runData(array|Closure $data): static
    {
        $this->runData = $data;

        return $this;
    }

    /**
     * What the review calls the generated fields (spec 71), in place of a heading
     * made from the field's name; the AI never sees them. A closure gets
     * Filament's injection plus `$userInput` and runs once, when the run starts.
     *
     * @param  array<string, string>|Closure  $labels  see {@see AiGenerator::fieldLabels()}
     */
    public function fieldLabels(array|Closure $labels): static
    {
        $this->fieldLabels = $labels;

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

    /**
     * Pass the field metadata on to a rows generator (spec 61): the closure
     * forms resolved here with Filament injection and `$userInput`.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function applyFieldMetadataTo(AiGenerator $generator, array $userInput): void
    {
        $metadata = $this->getFieldMetadata(['userInput' => $userInput]);

        if ($metadata === null) {
            return;
        }

        $generator->fieldMetadata($metadata)
            ->fieldMetadataInstructions($this->getFieldMetadataInstructions(['userInput' => $userInput]));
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
     * SolarisBatchRun::results(). Ignored on a custom-schema single call.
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
     * it). Returning null / '' keeps the default title. Ignored on a
     * custom-schema single call.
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

        $onePerCall = $this->resolveOnePerCall($userInput);
        $this->resolveExtract($userInput); // also rejects it on a run that would not use it

        if ($this->shouldPreview()) {
            $this->executeForReview($userInput, $onePerCall);

            return;
        }

        if ($this->source !== null) {
            $this->executeRecordsLoop($userInput, $onePerCall);

            return;
        }

        // A custom ->outputSchema() handler call: one structured call, raw array.
        if ($this->modelClass === null && $this->writeTerminal === null) {
            $this->executeSingleCall($userInput);

            return;
        }

        // From scratch (no ->sourceRecords()): the service seeds ->count() records
        // into the write terminal or the handler (Handle::bulk, so the handler gets
        // RowResult[]). The generator rejects what it cannot run (a write terminal
        // without forModel(), updateRecords() without a source).
        $this->executeFromScratch($userInput);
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
     * Seed-from-scratch run via the headless service (createRecords, or a
     * forModel() handler). The service throws on an AI failure (wrapped as
     * BatchGenerationException); convert it to the action's notification.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function executeFromScratch(array $userInput): void
    {
        $generator = $this->makeFromScratchGenerator($userInput);

        if ($this->mayQueueWithoutSource() && $this->isQueued($userInput)) {
            $run = $generator->runQueued($this->queuedRunOptions($userInput));

            // On the sync queue the run is already done, and its completion notification sent.
            if ($run->refresh()->status === BatchRunStatus::Processing) {
                $this->sendQueuedStartedNotification();
            }

            return;
        }

        try {
            $generator->runInline($this->inlineRunOptions($userInput, tracked: false));
        } catch (BatchGenerationException $e) {
            $this->notifyCallFailure($e);
        }
    }

    /**
     * Whether a run without ->sourceRecords() can go on the queue (spec 70): it
     * writes records, or has a ->forModel() handler that is a class. A closure
     * handler only with a plain queued() and a {@see reviewUsing()} configurator
     * to restore it; with a closure-gated flag that may only be there for
     * `canReview()`. Otherwise queued(true) is rejected in validateConfiguration()
     * and a closure-gated flag is ignored: the run stays inline.
     */
    protected function mayQueueWithoutSource(): bool
    {
        if ($this->writeTerminal !== null) {
            return true;
        }

        return $this->modelClass !== null
            && (is_string($this->handler) || ($this->queued === true && $this->reviewConfigurator !== null));
    }

    /**
     * Set ->runData(), ->fixedAttributes() and ->fieldLabels() on a new run. Not for a refine or
     * commit of a staged run: that uses the values stored with it, and on a
     * later request the closures could give others.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function applyRunValues(AiGenerator $generator, Create|Update|Handle $destination, array $userInput): void
    {
        $generator->runData($this->resolveRunValues('runData', $this->runData, $userInput));
        $generator->fieldLabels($this->resolveRunValues('fieldLabels', $this->fieldLabels, $userInput));

        if ($destination instanceof Create) {
            $destination->fixedAttributes($this->resolveRunValues('fixedAttributes', $this->fixedAttributes, $userInput));
        }
    }

    /**
     * @param  array<string, mixed>|Closure  $values
     * @param  array<string, mixed>  $userInput
     * @return array<string, mixed>
     */
    protected function resolveRunValues(string $setter, array|Closure $values, array $userInput): array
    {
        $resolved = $this->evaluate($values, ['userInput' => $userInput]);

        if (! is_array($resolved)) {
            throw new RuntimeException("AiGenerateAction ->{$setter}() must be an array or a closure that returns one; got ".get_debug_type($resolved).'.');
        }

        return $resolved;
    }

    /**
     * The user-facing notification for a failed AI call, translated from the
     * AiException (a BatchGenerationException carries it as its cause).
     */
    protected function notifyCallFailure(AiException|BatchGenerationException $e): void
    {
        $cause = $e instanceof BatchGenerationException ? $e->getPrevious() : $e;

        SolarisNotification::sendAiErrorNotification(
            $cause instanceof AiException ? $cause : new AiException($e->getMessage(), (int) $e->getCode(), $e),
            $this->getName(),
        );
    }

    /**
     * Translate this action's resolved from-scratch config into a headless
     * {@see AiGenerator} (forModel, no source): ->count() generated or
     * ->extract()ed rows into createRecords or the handler.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function makeFromScratchGenerator(array $userInput, bool $forStagedRun = false): AiGenerator
    {
        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();
        // A refine / commit of a staged run sends no files: the staged rows carry the run.
        $attachments = $forStagedRun ? [] : $this->resolveAttachments($userInput);
        $rows = $this->resolveExtract($userInput) ? Rows::extract() : Rows::generate($this->resolveRecordCount($userInput));
        $destination = $this->withResultCollection($this->resolveFromScratchDestination($userInput));

        $generator = $this->baseGenerator($provider, $model, $attachments)
            ->inputRows($rows->userInput($userInput))
            ->resultsTo($destination);

        $this->applyInstructionTo($generator, withRows: false);

        $this->applySanitizersTo($generator);
        $this->applyFieldMetadataTo($generator, $userInput);

        if (! $forStagedRun) {
            $this->applyRunValues($generator, $destination, $userInput);
        }

        return $generator;
    }

    /**
     * The from-scratch destination: a forModel() handler gets every generated
     * row at once (Handle::bulk, RowResult[]); otherwise the write terminal with
     * this action's write hooks (Update is passed on so the generator rejects it).
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function resolveFromScratchDestination(array $userInput): Create|Update|Handle
    {
        if ($this->handler === null) {
            return $this->withWriteHooks($this->writeTerminal === RecordWriter::UPDATE ? Update::records() : Create::records());
        }

        /** @var class-string<ChunkHandler>|Closure $handler validateConfiguration() allows only a ChunkHandler class here */
        $handler = $this->handler;

        return $this->applyHandlerRetries(Handle::bulk($this->wrapChunkHandler($handler, $userInput)));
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
     * The generator setup every execute path shares. Both ->forModel() and
     * ->outputSchema() are passed on when set, so the generator's validateRun()
     * rejects the pair.
     *
     * @param  array<int, File>  $attachments
     */
    protected function baseGenerator(mixed $provider, ?string $model, array $attachments): AiGenerator
    {
        $generator = AiGenerator::make()
            ->eventSource($this->getName(), static::class)
            ->provider($provider, $model)
            ->timeout($this->resolveTimeout())
            ->options($this->resolveGenerationOptions())
            ->attachments($attachments)
            ->forLivewire($this->getLivewire())
            ->forUser(auth()->user());

        if ($this->modelClass !== null) {
            $generator->forModel($this->modelClass)
                ->only($this->onlyColumns)
                ->except($this->exceptColumns)
                ->columnHints($this->columnHints)
                ->columnEnums($this->columnEnums);
        }

        if ($this->schemaResolver !== null) {
            $generator->schema($this->schemaResolver);
        }

        if ($this->reviewConfigurator !== null) {
            $generator->reviewUsing($this->reviewConfigurator);
        }

        return $generator;
    }

    private function applyInstructionTo(AiGenerator $generator, bool $withRows): void
    {
        if ($this->promptBuilder !== null) {
            $generator->preset($this->promptBuilder);

            return;
        }

        $generator->prompt($this->wrapInstruction($withRows));
    }

    /**
     * Pre-wrap a Filament-DI instruction closure into the plain shape
     * {@see BatchPromptBuilder} expects — `fn($rows, $userInput)` for the records
     * loop, `fn($userInput)` from scratch and for the single call — so the
     * service stays Filament-free. A string/View passes through.
     */
    protected function wrapInstruction(bool $withRows): string|View|Closure
    {
        $instruction = $this->instruction;

        if (! $instruction instanceof Closure) {
            return $instruction ?? '';
        }

        return $withRows
            ? fn (array $rows, array $userInput): mixed => $this->evaluate($instruction, ['rows' => $rows, 'userInput' => $userInput])
            : fn (array $userInput): mixed => $this->evaluate($instruction, ['userInput' => $userInput]);
    }

    /**
     * A custom ->outputSchema() single call through the generator's
     * single-response path; the handler receives the raw structured array.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function executeSingleCall(array $userInput): void
    {
        $result = $this->runSingleCallViaGenerator($userInput);

        if ($result === null) {
            return;
        }

        try {
            $this->runHandler($result->data, $userInput);
        } catch (Throwable $e) {
            report($e);
            Notification::make()
                ->title(filament_solaris_trans('notifications.handler_error'))
                ->danger()
                ->send();
        }
    }

    /**
     * Resolve the single-call configuration and run it through the headless
     * AiGenerator. Returns null (after sending the error notification) when the
     * call fails, so the caller can short-circuit.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function runSingleCallViaGenerator(array $userInput): ?GenerationResult
    {
        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();

        // execute() routes here only without ->forModel(); validateConfiguration()
        // then guarantees ->outputSchema(). Not sanitized: the handler gets raw output.
        $generator = $this->baseGenerator($provider, $model, $this->resolveAttachments($userInput))
            ->prompt($this->renderSingleCallPrompt($userInput))
            ->callDetails($userInput);

        try {
            $result = $generator->runInline();
            assert($result instanceof GenerationResult);

            return $result;
        } catch (AiException|BatchGenerationException $e) {
            $this->notifyCallFailure($e);

            return null;
        }
    }

    /**
     * The single-call prompt: the instruction (preset/closure/View resolved) plus the
     * `## User context` block.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function renderSingleCallPrompt(array $userInput): string
    {
        $instruction = $this->promptBuilder?->renderInstruction($userInput) ?? $this->wrapInstruction(withRows: false);

        if ($instruction instanceof Closure) {
            $instruction = $instruction($userInput);
        }

        return BatchPromptBuilder::appendUserContext(
            (string) ($instruction instanceof View ? $instruction->render() : $instruction),
            $userInput,
        );
    }

    /**
     * Invoke the single-call handler with the raw structured array, telling
     * {@see HandlerInvocations} the exact value it received.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $userInput
     */
    protected function runHandler(array $payload, array $userInput): void
    {
        HandlerInvocations::notify(static::class, $payload);

        // validateConfiguration() rejects a class-string handler on a custom-schema single call.
        assert($this->handler instanceof Closure);

        $this->evaluate($this->handler, [
            'data' => $payload,
            'userInput' => $userInput,
        ]);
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
     * Resolve the (possibly closure-gated) ->extract() flag with `$userInput`
     * and enforce its rules on the resolved value.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function resolveExtract(array $userInput): bool
    {
        if (! $this->evaluate($this->extract, ['userInput' => $userInput])) {
            return false;
        }

        if ($this->recordCountExplicit) {
            throw new RuntimeException('AiGenerateAction ->extract() and ->count() are mutually exclusive: extract() reads as many records as the input holds.');
        }

        if ($this->source !== null) {
            throw new RuntimeException('AiGenerateAction ->extract() is incompatible with ->sourceRecords() — the source already defines the rows.');
        }

        if ($this->schemaResolver !== null) {
            throw new RuntimeException('AiGenerateAction ->extract() needs ->forModel(); a custom ->outputSchema() single call returns no records.');
        }

        return true;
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
     * The action's own rules: how its setters map onto one generator run. Rules
     * about the run itself (->forModel() with ->outputSchema(), a write terminal
     * without ->forModel(), updateRecords() without a source) are the generator's
     * validateRun(), which fires before any AI call, run row or job.
     */
    private function validateConfiguration(): void
    {
        $hasModel = $this->modelClass !== null;

        // The single-call path would otherwise make an unstructured call.
        if ($this->schemaResolver === null && ! $hasModel) {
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

        // A custom-schema single call hands `$data` to a Closure; a forModel()
        // single call hands every row at once, so a class must be a ChunkHandler.
        if (is_string($this->handler) && $this->source === null) {
            if (! $hasModel) {
                throw new RuntimeException('AiGenerateAction ->handleUsing(class-string) needs ->sourceRecords() or ->forModel(); a custom-schema single call takes a Closure.');
            }

            if (! is_subclass_of($this->handler, ChunkHandler::class)) {
                throw new RuntimeException('AiGenerateAction ->handleUsing(class-string) on a ->forModel() single call (no ->sourceRecords()) needs a class implementing '.ChunkHandler::class."; got {$this->handler}.");
            }
        }

        if ($this->chunkHandler !== null && $this->source === null) {
            throw new RuntimeException('AiGenerateAction ->handleChunkUsing() needs ->sourceRecords().');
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

        if ($this->fixedAttributes !== [] && $this->writeTerminal !== RecordWriter::CREATE) {
            throw new RuntimeException('AiGenerateAction ->fixedAttributes() needs ->createRecords().');
        }

        $isSingleCall = $this->source === null && ! $hasModel && $this->writeTerminal === null;

        if ($this->runData !== [] && $isSingleCall) {
            throw new RuntimeException('AiGenerateAction ->runData() needs ->forModel() or ->sourceRecords(); a custom ->outputSchema() single call hands its data straight to your handler.');
        }

        // Queued guards — only validate when the flag is statically true.
        // A Closure-gated queued flag is deferred to execution time.
        // With a source, the generator rejects a closure handler itself.
        if ($this->queued === true && $this->source === null && ! $this->mayQueueWithoutSource()) {
            throw new RuntimeException($isSingleCall
                ? 'AiGenerateAction ->queued() requires ->sourceRecords() or ->forModel() with a handler, or ->createRecords() / ->updateRecords(); a single-call handler cannot be queued.'
                : 'AiGenerateAction ->queued() cannot queue a closure handler; use a class implementing ChunkHandler, or run inline.');
        }

        if ($this->shouldPreview()) {
            // The custom ->outputSchema() single call returns one raw array: no rows to review.
            if ($this->source === null && ! $hasModel) {
                throw new InvalidArgumentException('AiGenerateAction ->withPreview() needs rows to review: ->sourceRecords(), or ->forModel() generating records from scratch; a custom ->outputSchema() single call has none.');
            }
        }
    }

    /**
     * Review the generated rows before anything is written (spec 59): the run is
     * staged inline, then a review overlay opens on the staged rows, where the
     * user comments, lets the AI refine, and approves (writes) or discards.
     * Needs rows (->sourceRecords() or a ->forModel() run from scratch).
     *
     * With ->queued() (spec 60) the run is staged on the queue instead: the user
     * is told the review is being prepared and gets a "ready for review"
     * notification linking to the review page. Its config must then be storable
     * on the run — closures need a {@see reviewUsing()} configurator.
     */
    public function withPreview(bool $preview = true): static
    {
        // Not parent::withPreview(): that opens the AiFormAction preview modal.
        $this->preview = $preview;

        return $this;
    }

    /**
     * The configurator that restores what a run's stored config cannot carry
     * (closures, tools) when the queue or the review page rebuilds the
     * generator, and decides who may review the run (spec 60). Passed on to
     * the generator of every run of this action.
     *
     * @param  class-string<StagedRunConfigurator>  $class
     */
    public function reviewUsing(string $class): static
    {
        // Validated now, so a wrong class fails where it is configured.
        AiGenerator::make()->reviewUsing($class);

        $this->reviewConfigurator = $class;

        return $this;
    }

    /** @return class-string<StagedRunConfigurator>|null */
    public function getReviewConfigurator(): ?string
    {
        return $this->reviewConfigurator;
    }

    /** Show the review overlay as a slide-over instead of a full-screen modal. */
    public function previewSlideOver(bool $slideOver = true): static
    {
        $this->previewSlideOver = $slideOver;

        return $this;
    }

    public function isPreviewSlideOver(): bool
    {
        return $this->previewSlideOver;
    }

    /**
     * The AiFormAction preview's loading modal never applies: a staged run
     * opens its own overlay ({@see self::REVIEW_ACTION}).
     */
    protected function isPreviewLoading(): bool
    {
        return false;
    }

    /**
     * Conversational refinement is not supported: rejected at configuration
     * (a closure too — it cannot be resolved yet). Disabling it is a no-op.
     */
    public function conversational(bool|Closure $conversational = true): static
    {
        if ($conversational !== false) {
            throw new InvalidArgumentException('AiGenerateAction does not support ->conversational(); conversational refinement is only available on AiFormAction.');
        }

        return $this;
    }

    /**
     * The AiFormAction preview modal's accept / refine: never reached here — a
     * ->withPreview() run is reviewed in its own overlay, and conversational is
     * rejected at configuration. Unreachable guards required by SolarisAction.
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

    // ── Review before writing (spec 59) ──────────────────────────

    /**
     * Stage the run (inline, nothing written) and open the review overlay on it.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function executeForReview(array $userInput, bool $onePerCall): void
    {
        $this->ensureReviewable();

        // A closure-gated ->queued() is only known now.
        if (($this->source !== null || $this->mayQueueWithoutSource()) && $this->isQueued($userInput)) {
            $this->stageForReviewOnQueue($userInput, $onePerCall);

            return;
        }

        try {
            $run = $this->makeReviewGenerator($userInput, $onePerCall)->stageInline($this->reviewRunOptions($userInput));
        } catch (BatchGenerationException $e) {
            $this->notifyCallFailure($e);

            return;
        }

        // An empty source, or the AI found no records: the run is completed, there is nothing to review.
        if ($run->status === BatchRunStatus::Completed) {
            Notification::make()
                ->title((string) filament_solaris_trans('notifications.nothing_found'))
                ->info()
                ->send();

            return;
        }

        // Bind the run to the record the action is mounted on (none for a header action).
        if (($record = $this->reviewRecordIdentity()) !== null) {
            $run->forceFill(['meta' => [...($run->meta ?? []), 'review_record' => $record]])->save();
        }

        if ($this->redirectToReviewPage($run)) {
            return;
        }

        $this->openReview((string) $run->getKey());
    }

    /**
     * Send the user to the review page when one can host the run (spec 60 — a
     * panel with the plugin's review pages, or the app's own review URL): it
     * keeps the panel's navigation and gives the review a URL. Only a run the
     * page can rebuild goes there (an app resolver may give a URL for any
     * run), and only on a panel this user may open (its visibility gate
     * included); the page does its own access checks. False when the overlay
     * has to host it.
     */
    protected function redirectToReviewPage(SolarisBatchRun $run): bool
    {
        $user = auth()->user();

        if (! ReviewRun::canBeReviewedHere($run) || $user === null || ($url = StagedRunReviewUrl::for($run, $user)) === null) {
            return false;
        }

        $this->getLivewire()->redirect($url);

        return true;
    }

    /**
     * Stage the run on the queue (spec 60) and close: the user is told the
     * review is being prepared, and is notified with a link to the review page
     * once it is ready. A config the queue cannot rebuild (closures without a
     * {@see reviewUsing()} configurator) is rejected by the generator before
     * any run row or AI call.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function stageForReviewOnQueue(array $userInput, bool $onePerCall): void
    {
        try {
            $run = $this->makeReviewGenerator($userInput, $onePerCall)->stageQueued($this->queuedRunOptions($userInput));
        } catch (BatchGenerationException $e) {
            // As inline. An AI failure on the worker is staged as a failed row instead;
            // stageQueued() has already marked a run it created Failed.
            $this->notifyCallFailure($e);

            return;
        }

        // Bind the run to the record the action is mounted on. A single JSON key
        // update: a worker may already be writing to the run.
        if (($record = $this->reviewRecordIdentity()) !== null) {
            SolarisBatchRun::query()->whereKey($run->getKey())->update(['meta->review_record' => $record]);
        }

        // Only while it is still being prepared: a run that finished on the spot
        // (sync queue) has already sent its ready or failure notification.
        if ($run->refresh()->status === BatchRunStatus::Staging) {
            Notification::make()
                ->title((string) filament_solaris_trans('notifications.staging_queued'))
                ->info()
                ->send();
        }
    }

    /**
     * The overlay is bound to its run by an HMAC over the run, this action, the
     * page and the user: without an app key or a signed-in user it could not be.
     */
    protected function ensureReviewable(): void
    {
        if (blank(config('app.key'))) {
            throw new RuntimeException('AiGenerateAction ->withPreview() needs an application key (app.key) to bind the review overlay to its run.');
        }

        // Only the run's owner may review it: a run staged without a user could
        // never be opened, refined, approved or discarded from the overlay.
        if (auth()->user() === null) {
            throw new RuntimeException('AiGenerateAction ->withPreview() needs a signed-in user: the review overlay only acts for the user the run is staged for.');
        }
    }

    /**
     * Mount the overlay for a run staged by this action on this page, on top of
     * this action: it is this action's nested modal action, so it is resolved
     * through this action on every later request.
     */
    protected function openReview(string $runId): void
    {
        $this->getLivewire()->mountAction(self::REVIEW_ACTION, [
            'runId' => $runId,
            'reviewToken' => $this->reviewToken($runId),
        ]);
    }

    /**
     * The generator a review run is staged, refined and committed with: the
     * records loop or the from-scratch run, built from this action's config —
     * for a refine / commit without resolving the source or files again.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function makeReviewGenerator(array $userInput, bool $onePerCall, bool $forStagedRun = false): AiGenerator
    {
        return $this->source !== null
            ? $this->makeBatchGenerator($userInput, $onePerCall, $forStagedRun)
            : $this->makeFromScratchGenerator($userInput, $forStagedRun);
    }

    /**
     * The `Inline` options of every step of a review (stage, refine, commit) —
     * the same retries, completion handlers, message and failure report.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function reviewRunOptions(array $userInput): Inline
    {
        return $this->inlineRunOptions($userInput, tracked: true);
    }

    /**
     * The overlay: a nested action showing the review component for the run
     * this action staged. Nothing but the run id and its token travels between
     * requests; each request re-resolves this action (and so the overlay) from
     * the page, and a review request rebuilds the generator from this action's
     * config and the run's stored user input.
     */
    protected function makeReviewAction(): Action
    {
        return Action::make(self::REVIEW_ACTION)
            ->modalHeading(fn (): string => (string) filament_solaris_trans('review.heading'))
            ->slideOver($this->previewSlideOver)
            ->modalWidth($this->previewSlideOver ? Width::SevenExtraLarge : Width::Screen)
            // Filament scrolls a slide-over's window but not a full-screen modal's (fixed, 100dvh,
            // no overflow): without this, rows below the fold and the review's buttons are out of reach.
            ->extraModalWindowAttributes(['style' => 'overflow-y: auto'])
            ->modalContent(fn (array $arguments): View => view('filament-solaris::review.overlay', [
                'runId' => (string) $arguments['runId'],
            ]))
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            // Only an explicit close (or approve / discard) ends the review, never a stray click or Escape.
            // The close button is our own: it asks first while the run is still Staged.
            ->modalCloseButton(false)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->extraModalFooterActions(fn (Action $action): array => [$this->makeCloseReviewAction($action)])
            ->modalFooterActionsAlignment(Alignment::End)
            ->stickyModalFooter()
            // Approve / discard close the overlay and this action under it; so does closing the overlay
            // (the run then stays Staged until it is pruned).
            ->cancelParentActions()
            ->cancelParentActionsOnClose()
            ->mountUsing(function (Action $action, array $arguments): void {
                if (! $this->ownsReview($arguments)) {
                    $action->cancel();
                }
            })
            ->action(function (Action $action, array $arguments): void {
                $this->handleReviewRequest($action, $arguments);
            });
    }

    /**
     * Relay a request of the review component (refine / commit / discard) for
     * the run this action staged — any other run or a forged token is ignored —
     * then answer the component. The overlay stays open after a refine and
     * after a failure; it closes after an approve or discard.
     *
     * @param  array<string, mixed>  $arguments  `runId` + `reviewToken` from the mount, `reviewRunId` + `reviewOperation` + `reviewMessage` (+ `reviewRows` for refine_all) from the request
     */
    protected function handleReviewRequest(Action $review, array $arguments): void
    {
        $operation = ReviewOperation::tryFrom((string) ($arguments['reviewOperation'] ?? ''));
        $message = $arguments['reviewMessage'] ?? null;

        if (
            $operation === null
            || ($arguments['reviewRunId'] ?? null) !== ($arguments['runId'] ?? null)
            || ! $this->performReviewOperation($operation, $arguments, is_string($message) ? $message : null)
            || $operation === ReviewOperation::Refine
            || $operation === ReviewOperation::RefineAll
        ) {
            $review->halt();
        }
    }

    /**
     * Perform a review operation on the overlay's run — only with a valid token
     * for it, and only for a run this action staged on this page — then answer
     * the review component. Returns whether the operation went through.
     *
     * @param  array<string, mixed>  $arguments  the overlay's `runId` + `reviewToken`
     */
    protected function performReviewOperation(ReviewOperation $operation, array $arguments, ?string $message = null): bool
    {
        if (! $this->ownsReview($arguments)) {
            return false;
        }

        /** @var string $runId ownsReview() checked it */
        $runId = $arguments['runId'];
        $run = SolarisBatchRun::query()->find($runId);

        // The run must have been staged by this action on this page: an action of the
        // same name elsewhere would write it through its own destination.
        if ($run !== null && ! $this->stagedHere($run)) {
            return false;
        }

        $ok = $operation->handle(
            $runId,
            function (SolarisBatchRun $run) use ($operation): AiGenerator {
                // Discarding writes nothing and calls no AI: no generator config needed.
                if ($operation === ReviewOperation::Discard) {
                    return AiGenerator::make();
                }

                $userInput = $this->stagedUserInput($run);

                return $this->makeReviewGenerator($userInput, $this->resolveOnePerCall($userInput), forStagedRun: true);
            },
            $message,
            fn (SolarisBatchRun $run): Inline => $this->reviewRunOptions($this->stagedUserInput($run)),
            // Apply to all rows (spec 64): the ids come from the client; the generator keeps only this run's non-excluded rows.
            is_array($arguments['reviewRows'] ?? null) ? array_values($arguments['reviewRows']) : null,
        );

        $this->getLivewire()->dispatch(ReviewStagedRun::UPDATED, runId: $runId, operation: $operation->value, ok: $ok);

        // A queued-staged run is approved on the queue (spec 60): the overlay closes while it is written.
        if ($ok && $operation === ReviewOperation::Commit && $run?->refresh()->status === BatchRunStatus::Processing) {
            Notification::make()->info()->title((string) filament_solaris_trans('reviews.page.writing_started'))->send();
        }

        return $ok;
    }

    /** Whether the run was staged by this action on this page (and on the record it is mounted on). */
    protected function stagedHere(SolarisBatchRun $run): bool
    {
        return $run->action_name === $this->getName()
            && $run->page === $this->getLivewire()::class
            && ($run->meta['review_record'] ?? null) === $this->reviewRecordIdentity();
    }

    /**
     * The overlay's run while it is still in review, or null — also for a
     * forged token or a run staged elsewhere.
     *
     * @param  array<string, mixed>  $arguments  the overlay's `runId` + `reviewToken`
     */
    protected function stagedReviewRun(array $arguments): ?SolarisBatchRun
    {
        if (! $this->ownsReview($arguments)) {
            return null;
        }

        $run = SolarisBatchRun::query()->find($arguments['runId']);

        return $run !== null && $run->status === BatchRunStatus::Staged && $this->stagedHere($run) ? $run : null;
    }

    /**
     * The overlay's close button. While the run is Staged it asks first, with
     * the run's counts: Keep for later (close; the run stays Staged), Discard
     * review (as the Discard button) or Back to review (the modal's cancel).
     * Once the run has left review it just closes.
     */
    protected function makeCloseReviewAction(Action $review): Action
    {
        return Action::make(self::CLOSE_REVIEW_ACTION)
            ->label((string) filament_solaris_trans('review.close.label'))
            ->color('gray')
            ->modal(fn (): bool => $this->stagedReviewRun($review->getArguments()) !== null)
            ->requiresConfirmation()
            ->modalIcon(SolarisIcon::ReviewCloseConfirm->resolve())
            ->modalIconColor('warning')
            ->modalHeading((string) filament_solaris_trans('review.close.heading'))
            ->modalDescription(function () use ($review): ?string {
                $counts = $this->stagedReviewRun($review->getArguments())?->stagedRowCounts();

                return $counts === null ? null : (string) filament_solaris_trans('review.close.description', [
                    'ready' => $counts['ready'],
                    'failed' => $counts['failed'],
                    'drafts' => $counts['drafts'],
                ]);
            })
            ->modalSubmitActionLabel((string) filament_solaris_trans('review.close.keep'))
            ->modalCancelActionLabel((string) filament_solaris_trans('review.close.back'))
            ->extraModalFooterActions([
                Action::make(self::DISCARD_ON_CLOSE_ACTION)
                    ->label((string) filament_solaris_trans('review.close.discard'))
                    ->color('danger')
                    ->cancelParentActions()
                    ->action(function (Action $action) use ($review): void {
                        if (! $this->performReviewOperation(ReviewOperation::Discard, $review->getArguments())) {
                            $action->halt();
                        }
                    }),
            ])
            ->overlayParentActions()
            // Keep for later (and closing a run no longer in review) closes the overlay and this action.
            ->cancelParentActions()
            ->action(fn () => null);
    }

    // ── Unfinished reviews (spec 59) ─────────────────────────────

    /**
     * The signed-in user's Staged runs of this action on this page (and on
     * the record it is mounted on), newest first — the only runs the unfinished
     * reviews step resumes or discards. `$inProgress` adds the runs still being
     * prepared (`Staging`) or written after an approve on the queue, which the
     * step lists without Resume or Discard (spec 60).
     *
     * @return Builder<SolarisBatchRun>
     */
    protected function unfinishedReviews(bool $inProgress = false): Builder
    {
        $userId = auth()->id();

        return SolarisBatchRun::query()
            ->when(
                $inProgress,
                fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->whereIn('status', [BatchRunStatus::Staging, BatchRunStatus::Staged])
                    ->orWhere(fn (Builder $query) => $query
                        ->where('status', BatchRunStatus::Processing)
                        ->where('meta->staging->committing', true))),
                fn (Builder $query) => $query->where('status', BatchRunStatus::Staged),
            )
            ->where('action_name', $this->getName())
            ->where('page', $this->getLivewire()::class)
            ->when(
                $this->reviewRecordIdentity(),
                fn (Builder $query, string $record) => $query->where('meta->review_record', $record),
                fn (Builder $query) => $query->whereNull('meta->review_record'),
            )
            ->when($userId === null, fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->where('user_id', (string) $userId)
            ->latest()
            ->latest('id');
    }

    /**
     * The unfinished reviews the signed-in user may still review
     * ({@see SolarisBatchRun::canReview()}): a run whose configurator shuts its
     * stager out is not listed, so Resume never leads to a refusal; neither is
     * a run staged in another Filament tenant. Includes the runs still being
     * prepared or written ({@see unfinishedReviews()}). A run whose access
     * check throws is reported and left out ({@see unfinishedReviewAllowed()}).
     *
     * @return EloquentCollection<int, SolarisBatchRun>
     */
    protected function reviewableUnfinishedReviews(): EloquentCollection
    {
        return $this->unfinishedReviews(inProgress: true)->get()
            ->filter(fn (SolarisBatchRun $run): bool => $this->unfinishedReviewAllowed($run))
            ->values();
    }

    /** One unfinished review by a client-sent id, or null when it is not one of them (or the user may not review it). */
    protected function findUnfinishedReview(mixed $runId): ?SolarisBatchRun
    {
        $run = is_string($runId) ? $this->unfinishedReviews()->whereKey($runId)->first() : null;

        return $run !== null && $this->unfinishedReviewAllowed($run) ? $run : null;
    }

    /**
     * Whether the signed-in user may review the run in the current tenant. A
     * check that throws (a faulty configurator, a config that no longer
     * resolves) is reported and counts as no: one bad run never blocks the
     * action.
     */
    protected function unfinishedReviewAllowed(SolarisBatchRun $run): bool
    {
        try {
            return $run->belongsToCurrentTenant() && $run->canReview(auth()->user());
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * The step before a new run: the unfinished reviews with Resume and
     * Discard, and Start a new run anyway (its submit). Closing it closes this
     * action too.
     */
    protected function makeUnfinishedReviewsAction(): Action
    {
        return Action::make(self::RESUME_ACTION)
            ->modalHeading((string) filament_solaris_trans('review.unfinished.heading'))
            ->modalDescription((string) filament_solaris_trans('review.unfinished.description'))
            ->modalIcon(SolarisIcon::UnfinishedReviewsModal->resolve())
            ->modalWidth(Width::TwoExtraLarge)
            ->modalContent(function (Action $action): View {
                $reviewable = $this->reviewableUnfinishedReviews();
                $runs = $reviewable->take(self::UNFINISHED_REVIEWS_SHOWN);

                return view('filament-solaris::review.unfinished', [
                    'runs' => $runs,
                    'counts' => $runs->mapWithKeys(fn (SolarisBatchRun $run): array => [$run->id => $run->stagedRowCounts()])->all(),
                    // Runs still being prepared or written: listed, without Resume or Discard.
                    'inProgress' => $runs->mapWithKeys(fn (SolarisBatchRun $run): array => [$run->id => match ($run->status) {
                        BatchRunStatus::Staged => null,
                        BatchRunStatus::Staging => (string) filament_solaris_trans('reviews.state.preparing'),
                        default => (string) filament_solaris_trans('reviews.state.writing'),
                    }])->all(),
                    'more' => max(0, $reviewable->count() - $runs->count()),
                    'resumeAction' => $action->getModalAction(self::RESUME_RUN_ACTION),
                    'discardAction' => $action->getModalAction(self::DISCARD_RUN_ACTION),
                ]);
            })
            ->modalSubmitActionLabel((string) filament_solaris_trans('review.unfinished.start_new'))
            ->cancelParentActionsOnClose()
            ->registerModalActions([
                Action::make(self::RESUME_RUN_ACTION)
                    ->label((string) filament_solaris_trans('review.unfinished.resume'))
                    ->icon(SolarisIcon::UnfinishedReviewsResume->resolve())
                    ->size(Size::Small)
                    ->action(fn (array $arguments) => $this->resumeUnfinishedReview($arguments['runId'] ?? null)),
                Action::make(self::DISCARD_RUN_ACTION)
                    ->label((string) filament_solaris_trans('review.unfinished.discard'))
                    ->icon(SolarisIcon::ReviewRunDiscard->resolve())
                    ->color('danger')
                    ->size(Size::Small)
                    ->requiresConfirmation()
                    ->modalHeading((string) filament_solaris_trans('review.confirm.discard_heading'))
                    ->modalDescription((string) filament_solaris_trans('review.confirm.discard_description'))
                    ->action(fn (array $arguments) => $this->discardUnfinishedReview($arguments['runId'] ?? null)),
            ])
            ->action(fn () => $this->startNewRunAfterResumeStep());
    }

    /**
     * Start a new run anyway: close the step; this action's form shows, or —
     * without a form — this action runs (and stages) right away.
     */
    protected function startNewRunAfterResumeStep(): void
    {
        $livewire = $this->getLivewire();

        $livewire->unmountAction(cancelParentActions: false);

        // The step is gone: the action is back to its own modal (or none).
        $index = array_key_last($livewire->mountedActions);
        unset($livewire->mountedActions[$index]['arguments'][self::RESUME_STEP_ARGUMENT]);
        $this->arguments(Arr::except($this->getArguments(), self::RESUME_STEP_ARGUMENT));

        if (! $livewire->mountedActionHasSchema()) {
            $livewire->callMountedAction();
        }
    }

    /**
     * Resume one of the signed-in user's Staged runs of this action on this
     * page: on the review page when one can host it (spec 60 — a panel with
     * the plugin's review pages, or the app's own review URL), else in the
     * overlay, swapped in for the step (and this button) and bound like a
     * fresh run's.
     */
    protected function resumeUnfinishedReview(mixed $runId): void
    {
        $run = $this->findUnfinishedReview($runId);

        if ($run === null) {
            Notification::make()->warning()->title((string) filament_solaris_trans('review.notifications.not_found'))->send();

            return;
        }

        // The action may have changed since the run was staged: reopen the run
        // only if this action could stage it now.
        $this->validateConfiguration();

        if ($this->redirectToReviewPage($run)) {
            return;
        }

        $this->ensureReviewable();

        $livewire = $this->getLivewire();
        $livewire->unmountAction(cancelParentActions: false); // this button
        $livewire->unmountAction(cancelParentActions: false); // the step

        $this->openReview((string) $run->getKey());
    }

    /** Discard one of the listed runs, as the overlay's Discard does; the step stays open. */
    protected function discardUnfinishedReview(mixed $runId): void
    {
        $run = $this->findUnfinishedReview($runId);

        if ($run === null) {
            Notification::make()->warning()->title((string) filament_solaris_trans('review.notifications.not_found'))->send();

            return;
        }

        ReviewOperation::Discard->handle((string) $run->getKey(), fn (): AiGenerator => AiGenerator::make());
    }

    /**
     * The user input the run was staged with (the action's modal form), kept in
     * the run's meta so later requests rebuild the same generator.
     *
     * @return array<string, mixed>
     */
    protected function stagedUserInput(SolarisBatchRun $run): array
    {
        $userInput = $run->meta['userInput'] ?? [];

        return is_array($userInput) ? $userInput : [];
    }

    /**
     * Binds the overlay to the run this action staged on this page for the
     * signed-in user: an HMAC (app key) over the run id, this action's name, the
     * page's Livewire class and the user id.
     */
    protected function reviewToken(string $runId): string
    {
        return hash_hmac('sha256', implode('|', [
            'solaris-review',
            $runId,
            $this->getName(),
            $this->getLivewire()::class,
            (string) auth()->id(),
            $this->reviewRecordIdentity() ?? '',
        ]), (string) config('app.key'));
    }

    /**
     * The page's owner record (a relation manager's `getOwnerRecord()`) and the
     * record this action is mounted on (a per-row table action, a record page),
     * each as `morph class|key`, or null when there is neither. A review is
     * bound to them: a run staged under one owner or on one row's record is
     * never listed, resumed or acted on under another.
     */
    protected function reviewRecordIdentity(): ?string
    {
        $livewire = $this->getLivewire();

        // A relation manager (or any page mounted per owner record) shares its class across owners.
        $owner = method_exists($livewire, 'getOwnerRecord') ? $livewire->getOwnerRecord() : null;

        $parts = array_filter([
            $owner === null ? null : 'owner:'.self::recordIdentity($owner),
            ($record = $this->getRecord()) === null ? null : 'record:'.self::recordIdentity($record),
        ]);

        return $parts === [] ? null : implode('/', $parts);
    }

    /** `morph class|key` for a model, a hash of its content for an array record. */
    protected static function recordIdentity(mixed $record): string
    {
        return $record instanceof Model
            ? $record->getMorphClass().'|'.$record->getKey()
            : 'array|'.hash('sha256', (string) json_encode($record));
    }

    /**
     * Fails closed without an app key: no token can then be trusted.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function ownsReview(array $arguments): bool
    {
        $runId = $arguments['runId'] ?? null;
        $token = $arguments['reviewToken'] ?? null;

        return filled(config('app.key'))
            && is_string($runId)
            && is_string($token)
            && hash_equals($this->reviewToken($runId), $token);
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
     * {@see AiGenerator}; the service makes the agent call itself.
     *
     * With `$forStagedRun` (a refine / commit of a staged run) the source is
     * not resolved and no files are: the staged rows carry the input, and the
     * generator only needs the run's shape (rows per call, per-row files).
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function makeBatchGenerator(array $userInput, bool $onePerCall = false, bool $forStagedRun = false): AiGenerator
    {
        ['provider' => $provider, 'model' => $model] = $this->resolveProviderAndModel();
        $attachments = $forStagedRun ? [] : $this->resolveAttachments($userInput);
        $destination = $this->withResultCollection($this->resolveBatchDestination($userInput));

        $generator = $this->baseGenerator($provider, $model, $attachments)
            ->inputRows($this->makeSourceRows($userInput, $onePerCall, $forStagedRun ? [] : null))
            ->resultsTo($destination);

        $this->applyInstructionTo($generator, withRows: true);

        $this->applySanitizersTo($generator);
        $this->applyFieldMetadataTo($generator, $userInput);

        if (! $forStagedRun) {
            $this->applyRunValues($generator, $destination, $userInput);
        }

        return $generator;
    }

    /**
     * The records-loop input: batched rows (->batchSize() per call), or one call
     * per row with the ->rowAttachments() closure wrapped for Filament DI.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function makeSourceRows(array $userInput, bool $onePerCall, ?array $source = null): SourceRows|PerRowSource
    {
        $rows = Rows::from($source ?? $this->resolveRecordsSource($userInput))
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
     * RowResult) and reported to {@see HandlerInvocations}. A class-string passes through so it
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
            HandlerInvocations::notify(static::class, $result);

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
     * (`$rows` — also as `$data`, the forModel() single call's name — and
     * `$userInput`) and reported to {@see HandlerInvocations}. A class-string passes through so it
     * can travel to the queue worker.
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
            HandlerInvocations::notify(static::class, $rows);

            return $this->evaluate($handler, [
                'rows' => $rows,
                'data' => $rows,
                'userInput' => $userInput,
            ]);
        };
    }

    /**
     * @return array<int, class-string>
     */
    protected function resolveCompletionHandlers(): array
    {
        return CompletionHandlerRunner::resolve($this->completionHandlers);
    }

    /**
     * The ->sourceRecords() value, a closure resolved; {@see Rows::from()}
     * materialises a Builder.
     *
     * @param  array<string, mixed>  $userInput
     * @return iterable<int, array<string, mixed>|Model>|Builder<Model>
     */
    protected function resolveRecordsSource(array $userInput = []): iterable|Builder
    {
        $source = $this->source instanceof Closure
            ? $this->evaluate($this->source, ['userInput' => $userInput])
            : $this->source;

        if ($source instanceof Builder || is_iterable($source)) {
            return $source;
        }

        throw new RuntimeException('AiGenerateAction ->sourceRecords() must yield a Builder, Collection, or array; got '.get_debug_type($source));
    }

    /**
     * The records-loop prompt builder; its identifier key matches AiGenerator's
     * (the model's primary key for updateRecords, else `_index`).
     */
    protected function makeBatchPromptBuilder(): BatchPromptBuilder
    {
        $identifierKey = $this->writeTerminal === RecordWriter::UPDATE && $this->modelClass !== null
            ? (new ($this->modelClass)())->getKeyName()
            : '_index';

        return new BatchPromptBuilder($identifierKey, $this->promptContextColumns);
    }

    /**
     * The records-loop prompt for one batch, as AiGenerator builds it.
     *
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @param  array<string, mixed>  $userInput
     */
    protected function buildBatchInstruction(array $batch, array $userInput): string
    {
        return $this->makeBatchPromptBuilder()->build($this->wrapInstruction(withRows: true), $batch, $userInput);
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

    /**
     * Assert that one of the AiGenerateAction fake's laravel/ai prompts matches the callback.
     *
     * @param  Closure(AgentPrompt): bool  $callback
     */
    public static function assertPrompted(Closure $callback): void
    {
        AiGenerateActionFake::getInstance()->assertPrompted($callback);
    }
}
