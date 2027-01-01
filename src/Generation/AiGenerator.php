<?php

namespace Statikbe\FilamentSolaris\Generation;

use Closure;
use Generator;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Files\File;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\StructuredAgentResponse;
use LogicException;
use RuntimeException;
use Statikbe\FilamentSolaris\Agents\ConversationalSolarisAgent;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Jobs\CommitStagedChunkJob;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Prompts\Presets\Preset;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Support\AiCallDescriptor;
use Statikbe\FilamentSolaris\Support\AiCaller;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchPromptBuilder;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\BatchSink;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\FailureReasons;
use Statikbe\FilamentSolaris\Support\Batch\FieldEnvelopes;
use Statikbe\FilamentSolaris\Support\Batch\HandlerTerminal;
use Statikbe\FilamentSolaris\Support\Batch\RecordsSchemaBuilder;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Runners\InlineRunner;
use Statikbe\FilamentSolaris\Support\Batch\Runners\QueuedRunner;
use Statikbe\FilamentSolaris\Support\Batch\StagedRowEditor;
use Statikbe\FilamentSolaris\Support\Batch\StagedRowRefinement;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunTenant;
use Statikbe\FilamentSolaris\Support\Batch\StagingWriter;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;
use Statikbe\FilamentSolaris\Support\GenerationOptions;
use Statikbe\FilamentSolaris\Support\Metadata\ClosureFieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;
use Statikbe\FilamentSolaris\Support\ModelSchemaResolver;
use Statikbe\FilamentSolaris\Support\PlainValues;
use Statikbe\FilamentSolaris\Support\PromptCallSettings;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;
use Statikbe\FilamentSolaris\Support\SolarisPromptLogger;
use Statikbe\FilamentSolaris\Support\StrictSchema;
use Statikbe\FilamentSolaris\Support\UploadedAttachment;
use Statikbe\FilamentSolaris\Support\UserInputUploads;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Throwable;
use UnexpectedValueException;
use WeakMap;

/**
 * Headless, Filament-free service that performs structured AI generation — a
 * single call ({@see GenerationResult}) or a records loop with write-back
 * ({@see BatchSummary}). Build it fluently and call {@see runInline()}.
 *
 * Usable from jobs, listeners, commands, and chainable (feed one result's
 * ->data into the next builder). Filament actions configure it from their own
 * resolved values; headless callers configure it directly.
 *
 * Unlike the action wrapper it throws on failure (single call → {@see AiException};
 * batch → per-batch {@see BatchGenerationException} captured in the summary)
 * instead of sending a UI notification — error presentation is the caller's concern.
 */
class AiGenerator
{
    /** `meta.staging.mode` of a run staged with {@see stageQueued()}: it is approved on the queue too. */
    /** `meta.staging.identified_by`: problem identifiers are the run-wide row position (0-based). */
    public const IDENTIFIED_BY_POSITION = 'position';

    /** `meta.staging.identified_by`: problem identifiers are an Update's record keys. */
    public const IDENTIFIED_BY_KEY = 'key';

    public const STAGING_MODE_QUEUED = 'queued';

    /** @var WeakMap<SolarisBatchRun, array{0: string, 1: StagedRunConfig}>|null decrypted staged configs, per run instance */
    private static ?WeakMap $decryptedConfigs = null;

    /** Staged rows per queued commit job (a multiple of the write chunk size, at least one chunk). */
    public const COMMIT_ROWS_PER_JOB = 100;

    protected string|View|Closure $prompt = '';

    /** Set by {@see Preset()}; then {@see $prompt} is empty. */
    protected ?Preset $preset = null;

    /** The preset's text, rendered once per run: {@see instruction()}. */
    private ?string $presetInstruction = null;

    /** @var ?Closure(JsonSchemaTypeFactory): array<string, Type> */
    protected ?Closure $schemaResolver = null;

    /** @var Lab|array<int|string, string>|string|null */
    protected Lab|array|string|null $provider = null;

    protected ?string $model = null;

    protected ?int $timeout = null;

    protected GenerationOptions $options;

    /** @var array<int, File> */
    protected array $attachments = [];

    /** @var ?iterable<mixed> */
    protected ?iterable $tools = null;

    protected string $sourceName = 'ai-generator';

    /** @var class-string */
    protected string $sourceClass = self::class;

    protected ?object $livewire = null;

    protected bool $hasUser = false;

    protected ?Authenticatable $user = null;

    protected bool $conversational = false;

    // ── Schema + run config ──────────────────────────────────────

    /** @var class-string|null */
    protected ?string $modelClass = null;

    /** @var array<string> */
    protected array $onlyColumns = [];

    /** @var array<string> */
    protected array $exceptColumns = [];

    /** @var array<string, string> */
    protected array $columnHints = [];

    /** @var array<string, array<int, mixed>> */
    protected array $columnEnums = [];

    /** @var Closure|Sanitizer|array<int, Closure|Sanitizer>|null */
    protected Closure|Sanitizer|array|null $sanitizer = null;

    /** @var array<string, Closure|Sanitizer|array<int, Closure|Sanitizer>> */
    protected array $fieldSanitizers = [];

    /** Set by {@see inputRows()}; read at run time, so later edits to the object count. */
    protected ?Rows $inputRows = null;

    /** Set by {@see resultsTo()}. */
    protected Create|Update|Handle|null $destination = null;

    /** The current run's options; filled at {@see runInline()} / {@see runQueued()} start. */
    protected Inline|Queued|null $runOptions = null;

    /** @var array<string, mixed>|null  set by {@see callDetails()}; null = the Rows user input */
    protected ?array $callUserInput = null;

    /** @var array<string, mixed> */
    protected array $callSourceData = [];

    /** @var class-string<StagedRunConfigurator>|null set by {@see reviewUsing()} */
    protected ?string $reviewConfigurator = null;

    /** @var array<string, mixed> set by {@see runData()} */
    protected array $runData = [];

    /** @var array<string, string> {@see fieldLabels()} */
    protected array $fieldLabels = [];

    /** @var array<string, mixed>|null those of the run this generator was rebuilt from or is refining; null: the destination's */
    protected ?array $storedFixedAttributes = null;

    /** Per-field metadata asked beside every value of a generated row (spec 61); null = off. */
    protected ?FieldMetadata $fieldMetadata = null;

    /** @var (Closure(array<string, mixed>): ?string)|string|null */
    protected Closure|string|null $fieldMetadataInstructions = null;

    public function __construct()
    {
        $this->options = new GenerationOptions;
        $this->setUp();
    }

    public static function make(): static
    {
        return new static;
    }

    // ── Testing ──────────────────────────────────────────────────

    /**
     * Answer every AI call of a headless run (inline or on the sync queue) with
     * the response: the `{records, failed}` envelope for a batched or
     * from-scratch call, the row's object per row, the object for a single call.
     *
     * @param  array<string, mixed>  $response
     */
    public static function fake(array $response = []): AiGeneratorFake
    {
        return AiGeneratorFake::activate($response);
    }

    /**
     * One response per AI call, in order (a retried call takes the next one).
     * A Throwable entry is thrown for its call, so the real retries run.
     *
     * @param  array<int, array<string, mixed>|Throwable>  $responses
     */
    public static function fakeEach(array $responses): AiGeneratorFake
    {
        return AiGeneratorFake::fakeEach($responses);
    }

    /**
     * Every AI call of a headless run fails with an AiException carrying the message.
     */
    public static function fakeError(string $message = 'AI service error'): AiGeneratorFake
    {
        return AiGeneratorFake::activateError($message);
    }

    public static function assertCalled(): void
    {
        AiGeneratorFake::getInstance()->assertCalled();
    }

    public static function assertNotCalled(): void
    {
        AiGeneratorFake::getInstance()->assertNotCalled();
    }

    public static function assertCalledTimes(int $count): void
    {
        AiGeneratorFake::getInstance()->assertCalledTimes($count);
    }

    /**
     * @param  Closure(array<string, mixed>): bool  $callback
     */
    public static function assertCalledWithUserInput(Closure $callback): void
    {
        AiGeneratorFake::getInstance()->assertCalledWithUserInput($callback);
    }

    /**
     * @param  Closure(array<int, File>): bool  $callback
     */
    public static function assertCalledWithAttachments(Closure $callback): void
    {
        AiGeneratorFake::getInstance()->assertCalledWithAttachments($callback);
    }

    /**
     * @param  Closure(array<int, array<string, mixed>>): bool  $callback
     */
    public static function assertCalledWithRows(Closure $callback): void
    {
        AiGeneratorFake::getInstance()->assertCalledWithRows($callback);
    }

    /**
     * Assert that one of the AiGenerator fake's laravel/ai prompts matches the callback.
     *
     * @param  Closure(AgentPrompt): bool  $callback
     */
    public static function assertPrompted(Closure $callback): void
    {
        AiGeneratorFake::getInstance()->assertPrompted($callback);
    }

    /**
     * Configure a reusable generator. Override in a subclass; runs for `new`,
     * `make()` and container resolution alike. Take a fresh instance per run —
     * see documentation/ai-generator.md.
     */
    protected function setUp(): void {}

    public function prompt(string|View|Closure $prompt): static
    {
        $this->prompt = $prompt;
        $this->preset = null;

        return $this;
    }

    /**
     * Use a preset for the instruction (spec 75), instead of {@see prompt()}: the
     * last one set wins. Its provider, model and options count where this
     * generator has none of its own.
     */
    public function preset(Preset $preset): static
    {
        $this->preset = $preset;
        $this->presetInstruction = null;
        $this->prompt = '';

        return $this;
    }

    /** The prompt, or the preset's: as text, so a run stores it like a string prompt. */
    protected function instruction(): string|View|Closure
    {
        if ($this->preset === null) {
            return $this->prompt;
        }

        return $this->presetInstruction ?? $this->renderPreset($this->callUserInput ?? $this->resolveUserInput());
    }

    /**
     * Render the preset for the run that starts: before the run exists, so one
     * that fails, as a translation without a language, leaves no run behind.
     *
     * @param  array<string, mixed>|null  $userInput  default: that of this run
     */
    private function startPreset(?array $userInput = null): void
    {
        $this->presetInstruction = $this->preset === null
            ? null
            : $this->renderPreset($userInput ?? $this->callUserInput ?? $this->resolveUserInput());
    }

    /** @param  array<string, mixed>  $userInput */
    private function renderPreset(array $userInput): string
    {
        return $this->preset->renderInstruction($userInput)
            // "At most 60 words" could be meant for all of them together.
            .($this->hasManyRowsPerCall() ? "\n\nApply this to each record separately." : '');
    }

    /**
     * A review goes on with the text the run was staged with; only a run that
     * couldn't store it renders it again.
     *
     * @param  array<string, mixed>  $userInput
     */
    private function resumePreset(SolarisBatchRun $run, array $userInput): void
    {
        $this->presetInstruction = null;

        if ($this->preset === null) {
            return;
        }

        if (($run->meta['review']['config'] ?? null) !== null) {
            $this->presetInstruction = self::decryptStagedConfig($run)->prompt;
        }

        $this->presetInstruction ??= $this->renderPreset($userInput);
    }

    private function hasManyRowsPerCall(): bool
    {
        return $this->inputRows !== null && ! $this->inputRows instanceof PerRowSource;
    }

    private function presetSettings(): PromptCallSettings
    {
        return $this->preset?->callSettings() ?? new PromptCallSettings;
    }

    /**
     * @param  Closure(JsonSchemaTypeFactory): array<string, Type>  $resolver
     */
    public function schema(Closure $resolver): static
    {
        $this->schemaResolver = $resolver;

        return $this;
    }

    /**
     * @param  Lab|array<int|string, string>|string|null  $provider
     */
    public function provider(Lab|array|string|null $provider, ?string $model = null): static
    {
        $this->provider = $provider;
        $this->model = $model;

        return $this;
    }

    public function timeout(?int $timeout): static
    {
        $this->timeout = $timeout;

        return $this;
    }

    /** Replaces earlier options; {@see StrictSchema()} and {@see providerOptions()} stay when these don't have them. */
    public function options(GenerationOptions $options): static
    {
        $this->options = $options->with(
            $options->strictSchema ?? $this->options->strictSchema,
            $options->providerOptions ?: $this->options->providerOptions,
        );

        return $this;
    }

    /**
     * Make the provider follow the response schema to the letter (spec 73):
     * OpenAI and others treat it as a hint otherwise. Default: the config's
     * `ai.default_strict_schema`. Not every model supports it. Updating records,
     * the AI can't empty a nullable column then.
     */
    public function strictSchema(bool $strict = true): static
    {
        $this->options = $this->options->with($strict, $this->options->providerOptions);

        return $this;
    }

    /**
     * Options of the provider's own API, by laravel/ai driver name, e.g.
     * `['openai' => ['reasoning' => ['effort' => 'low']]]`. Passed on as they are,
     * over what laravel/ai sends; after a failover only that provider's own.
     *
     * @param  array<string, array<string, mixed>>  $options  plain values
     */
    public function providerOptions(array $options): static
    {
        $this->options = $this->options->with($this->options->strictSchema, $options);

        return $this;
    }

    /**
     * An UploadedFile (a Livewire upload included) is converted at once, with its
     * type detected from the contents.
     *
     * @param  array<int, File|UploadedFile>  $attachments
     */
    public function attachments(array $attachments): static
    {
        $this->attachments = self::toFiles($attachments);

        return $this;
    }

    /** @return array<int, File> */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    /**
     * @param  array<int, File|UploadedFile>  $files
     * @return array<int, File>
     */
    private static function toFiles(array $files): array
    {
        return array_map(
            static fn (mixed $file): mixed => $file instanceof UploadedFile ? UploadedAttachment::make($file) : $file,
            $files,
        );
    }

    /**
     * @param  ?iterable<mixed>  $tools
     */
    public function tools(?iterable $tools): static
    {
        $this->tools = $tools;

        return $this;
    }

    /**
     * Event-source labels stamped onto the Solaris response/batch events and the
     * tracked run's action_name.
     *
     * @param  class-string|null  $sourceClass
     */
    public function eventSource(string $name, ?string $sourceClass = null): static
    {
        $this->sourceName = $name;
        $this->sourceClass = $sourceClass ?? $this->sourceClass;

        return $this;
    }

    /**
     * Extra details of the calls this generator makes, as the calling action
     * resolved them: its user input (a single call has no Rows to carry it)
     * and the form's source data. They travel with every call in its
     * {@see AiCallDescriptor}.
     *
     * @internal
     *
     * @param  array<string, mixed>|null  $userInput
     * @param  array<string, mixed>  $sourceData
     */
    public function callDetails(?array $userInput = null, array $sourceData = []): static
    {
        $this->callUserInput = $userInput;
        $this->callSourceData = $sourceData;

        return $this;
    }

    /**
     * Data for the app's own code, e.g. `['word_list_id' => 5]` (spec 70): in
     * handlers, write hooks, completion handlers and the completion message, as
     * {@see RowResult::$runData}, {@see WrittenRecord::$runData} and
     * {@see BatchSummary::$runData}. The AI never sees it, and neither does a
     * prompt closure. A review is approved with the data the run started with.
     *
     * Plain values only (pass a model's key). Stored readable with the run: ids,
     * no secrets.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException when a value is not a string, number, boolean, null or an array of these
     */
    public function runData(array $data): static
    {
        PlainValues::assert($data, 'AiGenerator: ->runData()');

        $this->runData = $data;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getRunData(): array
    {
        return $this->runData;
    }

    /**
     * What the review calls the fields, e.g. `['name' => __('company.name')]`
     * (spec 71): in place of a heading made from the field's name. The AI never
     * sees them. Stored when the run is staged, so in the language it is now.
     *
     * @param  array<string, string|\Stringable>  $labels  by field name; a field without one keeps its heading
     */
    public function fieldLabels(array $labels): static
    {
        $this->fieldLabels = array_filter(array_map(strval(...), $labels), filled(...));

        return $this;
    }

    public function forLivewire(?object $livewire): static
    {
        $this->livewire = $livewire;

        return $this;
    }

    /**
     * Run the single call through the conversational agent (adds a `_message`
     * field and persists the conversation for the user). Single calls only.
     */
    public function conversational(bool $conversational = true): static
    {
        $this->conversational = $conversational;

        return $this;
    }

    public function forUser(?Authenticatable $user): static
    {
        $this->hasUser = true;
        $this->user = $user;

        return $this;
    }

    /**
     * The configurator that restores what a staged run's stored config cannot
     * carry when the review page or the queue rebuilds this generator with
     * {@see fromStagedRun()}, and decides who may review the run (spec 60).
     * Stored on the run at staging.
     *
     * @param  class-string<StagedRunConfigurator>  $class
     */
    public function reviewUsing(string $class): static
    {
        $this->reviewConfigurator = self::validateConfigurator($class);

        return $this;
    }

    /** @return class-string<StagedRunConfigurator>|null */
    public function getReviewConfigurator(): ?string
    {
        return $this->reviewConfigurator;
    }

    /**
     * @return class-string<StagedRunConfigurator>
     */
    protected static function validateConfigurator(mixed $class): string
    {
        if (! is_string($class) || ! is_subclass_of($class, StagedRunConfigurator::class)) {
            throw new InvalidArgumentException('AiGenerator: ->reviewUsing() expects a class implementing '.StagedRunConfigurator::class.'; got '.(is_string($class) ? $class : get_debug_type($class)).'.');
        }

        return $class;
    }

    // ── Run API: what goes in, where results go ──────────────────

    /**
     * The rows of a run: {@see Rows::from()} rows to enrich, or {@see Rows::generate()}
     * rows to invent. Needs {@see resultsTo()}.
     */
    public function inputRows(Rows $rows): static
    {
        if ($this->inputRows !== null) {
            throw new InvalidArgumentException('AiGenerator: a run has one set of input rows; ->inputRows() was already called.');
        }

        $this->inputRows = $rows;

        return $this;
    }

    /**
     * Where the run's results go: write-back ({@see Create::records()} /
     * {@see Update::records()}) or your own code ({@see Handle::using()} /
     * {@see Handle::bulk()}). Without {@see inputRows()}, Create and Handle
     * generate one record from scratch.
     */
    public function resultsTo(Create|Update|Handle $destination): static
    {
        if ($this->destination !== null) {
            throw new InvalidArgumentException('AiGenerator: a run has one results destination; ->resultsTo() was already called.');
        }

        $this->destination = $destination;

        return $this;
    }

    // ── Schema + sanitizer setters (all modes) ───────────────────

    /**
     * @param  class-string  $modelClass
     */
    public function forModel(string $modelClass): static
    {
        $this->modelClass = $modelClass;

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
     * @param  array<string, string>  $hints  column => description text
     */
    public function columnHints(array $hints): static
    {
        $this->columnHints = $hints;

        return $this;
    }

    /**
     * @param  array<string, array<int, mixed>>  $enums  column => allowed values
     */
    public function columnEnums(array $enums): static
    {
        $this->columnEnums = $enums;

        return $this;
    }

    /**
     * Ask the model for metadata beside every field of a generated row (spec 61):
     * each field is sent as a `{value, ...metadata}` envelope and unwrapped before
     * anything else sees the row — sanitizers, writes and handlers get the plain
     * values, the metadata goes to `RowResult->metadata` (handlers) and
     * `WrittenRecord->metadata` (afterWritten hooks). Solaris never stores it.
     *
     * Without an argument: {@see EvidenceMetadata}. Pass any preset or your own
     * {@see FieldMetadata}, or a closure returning the keys
     * (`fn (JsonSchemaTypeFactory $schema) => [...]`); `null` turns it off. A
     * closure cannot reach a queue worker: on `runQueued()` / `stageQueued()`
     * only with a {@see reviewUsing()} configurator that restores it.
     *
     * Applies to runs with ->resultsTo(); a single structured call is not wrapped.
     *
     * @param  (Closure(JsonSchemaTypeFactory): array<string, Type>)|FieldMetadata|null  $metadata
     */
    public function fieldMetadata(FieldMetadata|Closure|null $metadata = null): static
    {
        $this->fieldMetadata = match (true) {
            func_num_args() === 0 => EvidenceMetadata::make(),
            $metadata instanceof Closure => new ClosureFieldMetadata($metadata),
            default => $metadata,
        };

        return $this;
    }

    public function getFieldMetadata(): ?FieldMetadata
    {
        return $this->fieldMetadata;
    }

    /**
     * Prompt language explaining the metadata keys; overrides the metadata's own
     * instructions(). A closure receives the run's `$userInput` array.
     *
     * @param  (Closure(array<string, mixed>): ?string)|string|null  $instructions
     */
    public function fieldMetadataInstructions(Closure|string|null $instructions): static
    {
        $this->fieldMetadataInstructions = $instructions;

        return $this;
    }

    /** The metadata instructions, a closure called with the run's user input; null for the metadata's own. */
    public function getFieldMetadataInstructions(): ?string
    {
        $instructions = $this->fieldMetadataInstructions instanceof Closure
            ? ($this->fieldMetadataInstructions)($this->resolveUserInput())
            : $this->fieldMetadataInstructions;

        return $instructions === null ? null : (string) $instructions;
    }

    /** The prompt with the metadata fragment appended when field metadata is on. */
    protected function withMetadataPrompt(string $prompt): string
    {
        if ($this->fieldMetadata === null) {
            return $prompt;
        }

        return $prompt."\n\n".$this->fieldMetadata->promptFragment($this->getFieldMetadataInstructions());
    }

    /**
     * A row's property map, every field wrapped in its metadata envelope when on.
     *
     * @param  Closure(JsonSchemaTypeFactory): array<string, Type>  $properties
     * @return Closure(JsonSchemaTypeFactory): array<string, Type>
     */
    protected function wrapFields(Closure $properties): Closure
    {
        return $this->fieldMetadata?->wrap($properties) ?? $properties;
    }

    /**
     * What opens each returned record; null without field metadata.
     *
     * @param  bool|null  $nullIsNoAnswer  default: {@see nullIsNoAnswer()}
     */
    protected function fieldEnvelopes(?bool $nullIsNoAnswer = null): ?FieldEnvelopes
    {
        $properties = $this->resolveSingleCallSchemaResolver();

        return $this->fieldMetadata === null || $properties === null ? null : FieldEnvelopes::for($this->fieldMetadata, $properties, $nullIsNoAnswer ?? $this->nullIsNoAnswer());
    }

    /**
     * Whether null for an optional field means that the AI had nothing for it:
     * when it had to answer every field. Always so in a strict schema (spec 73).
     * With metadata too, but there only an update minds: it would empty the column.
     */
    private function nullIsNoAnswer(): bool
    {
        return $this->callOptions()->strictSchema === true
            || ($this->fieldMetadata !== null && $this->destination instanceof Update);
    }

    /**
     * Default sanitizer applied to every generated string value before write-back.
     * A closure wraps in CallableSanitizer, an array in CompositeSanitizer (pipeline).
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

    protected function resolveSanitizers(): ?SanitizerExecutor
    {
        if ($this->sanitizer === null && $this->fieldSanitizers === []) {
            return null;
        }

        return SanitizerExecutor::make($this->sanitizer, $this->fieldSanitizers);
    }

    // ── Run state, read from the run objects at run time ─────────

    /**
     * Source rows to enrich, or null for a from-scratch run.
     *
     * @return iterable<int, array<string, mixed>|Model>|null
     */
    protected function sourceRows(): ?iterable
    {
        /** @var iterable<int, array<string, mixed>|Model>|null */
        return $this->inputRows instanceof SourceRows || $this->inputRows instanceof PerRowSource
            ? $this->inputRows->getSource()
            : null;
    }

    /**
     * Rows per AI call; only meaningful (and only called) with source rows.
     */
    protected function perCall(): int
    {
        if (! $this->inputRows instanceof SourceRows) {
            throw new LogicException('perCall() requires source rows; call inputRows(Rows::from(...)) first.');
        }

        return $this->inputRows->getPerCall();
    }

    /**
     * @return array<int, string>
     */
    protected function contextColumns(): array
    {
        return $this->inputRows instanceof SourceRows || $this->inputRows instanceof PerRowSource
            ? $this->inputRows->getContext()
            : [];
    }

    /**
     * The context-column guard (spec 62) as a {@see BatchProcessor} precheck: with
     * context columns set, a row that has none of them fails before its AI call
     * ({@see BatchPromptBuilder::missingContextReason()}). Null without context
     * columns: every row is sent.
     *
     * @return (Closure(array<string, mixed>|Model): ?string)|null
     */
    protected function contextGuard(): ?Closure
    {
        if ($this->contextColumns() === []) {
            return null;
        }

        $builder = new BatchPromptBuilder($this->resolveIdentifierKey(), $this->contextColumns());

        return static fn (array|Model $row): ?string => $builder->missingContextReason($row);
    }

    /**
     * Records to invent on a from-scratch run; Create without inputRows() means one.
     */
    protected function recordCount(): int
    {
        return $this->inputRows instanceof GeneratedRows ? $this->inputRows->getCount() : 1;
    }

    /**
     * The prompt of a run without source rows, by what it asks for: a number of
     * new records, or every record in the input.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function promptWithoutSourceRows(array $userInput): string
    {
        return $this->withMetadataPrompt($this->inputRows instanceof ExtractedRows
            ? BatchPromptBuilder::fromExtraction($this->instruction(), $userInput)
            : BatchPromptBuilder::fromScratch($this->instruction(), $this->recordCount(), $userInput));
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveUserInput(): array
    {
        return $this->inputRows?->getUserInput() ?? [];
    }

    /**
     * The user input as a run or a queued job stores it ({@see UserInputUploads::forStorage()}).
     *
     * @return array<string, mixed>
     */
    protected function storableUserInput(): array
    {
        return UserInputUploads::forStorage($this->resolveUserInput());
    }

    /**
     * The destination when it writes records back (Create / Update); null for a
     * Handle destination or no destination.
     */
    protected function writeDestination(): Create|Update|null
    {
        return $this->destination instanceof Handle ? null : $this->destination;
    }

    protected function writeTerminal(): ?string
    {
        return match (true) {
            $this->destination instanceof Update => RecordWriter::UPDATE,
            $this->destination instanceof Create => RecordWriter::CREATE,
            default => null,
        };
    }

    protected function isTracked(): bool
    {
        return $this->runOptions instanceof Inline && $this->runOptions->isTracked();
    }

    /**
     * @return array<int, class-string>
     */
    protected function completionHandlers(): array
    {
        return $this->runOptions?->getCompletionHandlers() ?? [];
    }

    protected function attachesFailureReport(): bool
    {
        return $this->runOptions?->attachesFailureReport() ?? true;
    }

    // ── Terminals ────────────────────────────────────────────────

    /**
     * Run in this process. Without {@see resultsTo()} this is a single call (pass no
     * options); with it, a batch run configured by the optional {@see Inline} options.
     */
    public function runInline(?Inline $options = null): GenerationResult|BatchSummary
    {
        $this->validateRun(queued: false, options: $options);
        $this->startPreset();

        $this->runOptions = $options;

        if ($this->destination !== null) {
            return $this->runBatch();
        }

        return $this->runSingleStructuredCall();
    }

    /**
     * One more turn of a {@see conversational()} single call (spec 72): `$message`
     * is sent with the conversation so far, this generator's prompt and schema
     * apply again. The result is a whole new answer.
     *
     * It doesn't check whose conversation it is: never take the id from a request.
     *
     * @param  string|null  $conversationId  {@see GenerationResult::$conversationId}; null starts a conversation
     * @param  array<int, File|UploadedFile>  $files  for this message; the conversation has the earlier ones, so ->attachments() are not sent again
     *
     * @throws AiException
     */
    public function continueConversation(?string $conversationId, string $message, array $files = []): GenerationResult
    {
        $this->conversational = true;
        $this->validateRun(queued: false, options: null);
        $this->startPreset();

        return $this->runSingleStructuredCall($message, $conversationId, self::toFiles($files));
    }

    /**
     * Run like {@see runInline()}'s batch run — same rows, prompts, retries,
     * sanitizers and modes — but write nothing (spec 59): every generated row,
     * and every failed one with its reason, is staged on the returned run for
     * review. The run is always tracked (the staged rows belong to it and a
     * later refine / commit finds it by id) and ends `Staged`: no completion
     * handlers, notification or collected results until it is committed.
     *
     * Needs ->resultsTo(); the destination is kept for the commit.
     */
    public function stageInline(?Inline $options = null): SolarisBatchRun
    {
        $this->validateRun(queued: false, options: $options);
        $this->startPreset();

        if ($this->destination === null) {
            throw new InvalidArgumentException('AiGenerator: ->stageInline() needs ->resultsTo(Create::records() | Update::records() | Handle::…); a single call has no rows to review.');
        }

        $this->runOptions = $options;

        $rows = $this->sourceRows();
        $rows = $rows === null ? null : collect($rows)->values()->all();

        // An approve needs them from the stored config, so a config that cannot be stored fails before the AI call.
        if ($this->fixedAttributes() !== []) {
            $this->ensureStorableStagedConfig('->fixedAttributes() are stored with a run under review, but this run has');
        }

        // Before the run exists: a schema that fails to resolve leaves no run behind.
        $staging = $this->stagingMeta($rows);

        $run = $this->createTrackedRun($rows === null ? null : count($rows));

        try {
            $this->withStoredAttachments($run, function () use ($run, $rows, $staging): void {
                $run->update(['meta' => [...($run->meta ?? []), 'staging' => $staging, 'review' => $this->reviewMeta($run)]]);

                // Staged rows would touch the run once per insert; the status update below touches it once.
                Model::withoutTouchingOn([SolarisBatchRun::class], fn () => $this->stageRows($run, $rows, $staging['columns']));
            });
        } catch (Throwable $e) {
            $run->markCompleted(BatchRunStatus::Failed);

            throw $e;
        }

        // The reasons are written to the run in the database; the caller may approve with this instance.
        $run->refresh();
        $reasons = FailureReasons::ofRun($run);

        // Every row hit the same wall (credits, auth, provider down): nothing to review.
        if (($error = $run->stagedRunError()) !== null) {
            $run->markCompleted(BatchRunStatus::Failed);

            throw $reasons->toException($error);
        }

        $reasons->announce($this->sourceName, $run->id);

        if ($run->completeWhenNothingFound()) {
            return $run;
        }

        $run->update([
            'status' => BatchRunStatus::Staged,
            'total' => $run->total ?? $run->stagedRecords()->count(),
        ]);

        return $run;
    }

    /**
     * Stage on the queue (spec 60): {@see stageInline()}'s rows, prompts, retries,
     * sanitizers and staging rules, generated by {@see runQueued()}'s chunk jobs
     * (same chunks: one job per chunk, per row, or one from-scratch call). Every
     * worker rebuilds this generator from the run ({@see fromStagedRun()}, with
     * the {@see reviewUsing()} configurator's `configure()`), so the tools and
     * closure sanitizers it restores are there, and stages through a
     * {@see StagingWriter} at run-wide positions.
     *
     * Returns the run in `Staging`; once the last job is done it is `Staged` and
     * its user gets a "ready for review" notification (or `Failed` and a failure
     * notification when a job failed). No completion handlers run until the run
     * is approved. Rejected before any run row, dispatch or AI call when the run
     * could not be rebuilt from its stored config ({@see ensureRebuildableFromRun()}).
     *
     * Needs ->resultsTo(); the destination is kept for the commit.
     *
     * @throws InvalidArgumentException when there is no destination, the run is invalid, or it cannot be rebuilt from its stored config
     */
    public function stageQueued(?Queued $options = null): SolarisBatchRun
    {
        if ($this->destination === null) {
            throw new InvalidArgumentException('AiGenerator: ->stageQueued() needs ->resultsTo(Create::records() | Update::records() | Handle::…); a single call has no rows to review.');
        }

        $this->validateRun(queued: true, options: $options);
        $this->startPreset();

        // The workers, the review page and the approve all rebuild this generator from the run.
        $this->ensureRebuildableFromRun($options);

        $this->runOptions = $options;

        $this->ensureStorableStagedConfig();

        $rows = $this->sourceRows();
        $rows = $rows === null ? null : collect($rows)->values()->all();

        // Before the run exists: a schema, a per-row prompt or a run-level file that fails leaves no run behind.
        $staging = $this->stagingMeta($rows);
        $dispatch = $this->prepareQueuedStaging($rows, $staging['columns']);

        $run = $this->createTrackedRun($rows === null ? null : count($rows));

        try {
            $this->withStoredAttachments($run, function () use ($run, $staging, $dispatch): void {
                $review = $this->reviewMeta($run);
                self::assertRebuildable([], $review['blockers'], null);

                $run->update([
                    'status' => BatchRunStatus::Staging,
                    // How it was staged decides how it is approved (spec 60): on the queue.
                    'meta' => [...($run->meta ?? []), 'staging' => [...$staging, 'mode' => self::STAGING_MODE_QUEUED], 'review' => $review],
                ]);

                $dispatch($run);
            });
        } catch (Throwable $e) {
            $run->markCompleted(BatchRunStatus::Failed);

            throw $e;
        }

        return $run;
    }

    /**
     * Stage with the run-level files swapped for the run's copies on the review
     * disk ({@see ReviewFiles::store()}), so the config, jobs and AI calls hold
     * paths (spec 69). The originals come back: this instance may stage again.
     *
     * @param  Closure(): void  $stage
     */
    protected function withStoredAttachments(SolarisBatchRun $run, Closure $stage): void
    {
        $attachments = $this->attachments;

        try {
            $this->attachments = (new ReviewFiles)->store($run, $attachments);

            $stage();
        } finally {
            $this->attachments = $attachments;
        }
    }

    /**
     * Whether this generator's config can be stored on a run: encrypt a snapshot
     * for a run that is not saved. A sanitizer or schema object that does not
     * serialise, or a missing app key, only shows here.
     *
     * @param  string  $problem  how the message starts, up to what the run has
     *
     * @throws InvalidArgumentException
     */
    protected function ensureStorableStagedConfig(string $problem = 'this run cannot be rebuilt from its stored config (review page, queued staging), not even by a ->reviewUsing() configurator: it has'): void
    {
        $probe = new SolarisBatchRun;
        $probe->id = (string) Str::uuid();

        try {
            Crypt::encrypt($this->stagedRunConfig($probe));
        } catch (Throwable $e) {
            throw new InvalidArgumentException("AiGenerator: {$problem} a config that cannot be stored (".$e::class.').', 0, $e);
        }
    }

    /**
     * Resolve what the queued staging dispatch needs and can fail on before the
     * run exists (run-level files; per-row prompts and descriptors); the returned
     * closure dispatches the jobs for the run. It serializes the files again:
     * by then they are the run's stored copies ({@see withStoredAttachments()}).
     *
     * @param  array<int, array<string, mixed>|Model>|null  $rows
     * @param  array<int, string>  $columns  the response schema's fields
     * @return Closure(SolarisBatchRun): void
     */
    protected function prepareQueuedStaging(?array $rows, array $columns): Closure
    {
        // Only to fail before a run exists; the jobs get what is serialized at dispatch.
        $this->serializeAttachments($this->attachments);
        $userInput = $this->resolveUserInput();

        if ($rows === null) {
            $instruction = $this->promptWithoutSourceRows($userInput);

            return fn (SolarisBatchRun $run) => (new QueuedRunner)->dispatchSingleCall($run, $this->stagingRunConfig($run, 1), $instruction, $this->serializeAttachments($this->attachments));
        }

        $promptBuilder = new BatchPromptBuilder($this->resolveIdentifierKey(), $this->contextColumns());

        if ($this->inputRows instanceof PerRowSource) {
            $prepared = [];
            foreach ($rows as $row) {
                $skip = $promptBuilder->missingContextReason($row);
                $prompt = $skip === null ? $this->withMetadataPrompt($promptBuilder->buildSingle($this->instruction(), $row, $userInput)) : '';
                $prepared[] = [$row, $prompt, $this->stagingDescriptors([$row])[0], $skip];
            }

            $resolver = $this->inputRows->getAttachmentsResolver();

            return fn (SolarisBatchRun $run) => (new QueuedRunner)->dispatchEach(
                run: $run,
                config: $this->stagingRunConfig($run, count($prepared)),
                rows: $prepared,
                serializeRowFiles: fn (array|Model $row): array => $resolver === null
                    ? []
                    : $this->serializeAttachments($this->normalizeRowFiles($resolver($row))),
                attachments: $this->serializeAttachments($this->attachments),
                // A row whose files fail is staged as failed, as stageInline() does.
                failureSink: new StagingWriter($run, rowCount: count($rows), contextColumns: $this->contextColumns(), columns: $columns),
            );
        }

        $chunks = [...BatchProcessor::chunkRows($rows, $this->perCall())];

        return fn (SolarisBatchRun $run) => (new QueuedRunner)->dispatch(
            run: $run,
            config: $this->stagingRunConfig($run, count($chunks)),
            chunks: $chunks,
            renderPrompt: fn (array $chunk): string => $this->withMetadataPrompt($promptBuilder->build($this->instruction(), $chunk, $userInput)),
            buildDescriptors: fn (array $chunk): array => $this->stagingDescriptors($chunk),
            attachments: $this->serializeAttachments($this->attachments),
            precheck: $this->contextGuard(),
        );
    }

    /**
     * The worker config of a queued staging run: no sanitizers (the worker takes
     * them from the generator it rebuilds, closures restored) and no closures.
     */
    protected function stagingRunConfig(SolarisBatchRun $run, int $jobCount): BatchRunConfig
    {
        return $this->makeRunConfig($run, $jobCount, null, staging: true);
    }

    /**
     * Row descriptors for a queued staging job: the key an update matches on, and
     * the row described for its staged record ({@see StagingWriter::stagedSource()}).
     * Row data only ever sits inside that description.
     *
     * @param  array<int, array<string, mixed>|Model>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function stagingDescriptors(array $rows): array
    {
        $identifierKey = $this->resolveIdentifierKey();
        $contextColumns = $this->contextColumns();

        return array_map(static function (array|Model $row) use ($identifierKey, $contextColumns): array {
            $descriptor = [StagingWriter::SOURCE => StagingWriter::stagedSource($row, $contextColumns)];

            if ($identifierKey !== '_index') {
                $descriptor[$identifierKey] = $row instanceof Model ? $row->getKey() : ($row[$identifierKey] ?? null);
            }

            return $descriptor;
        }, array_values($rows));
    }

    /**
     * The staging terminal and sink of one queued staging job (spec 60), on the
     * generator the worker rebuilt from the run: its sanitizers, the run's schema
     * fields, and the job's rows by run-wide position — a batched update's keys
     * mapped to positions, each row's source as described at dispatch. Failures
     * without a row go after every position staged so far.
     *
     * @internal for {@see ProcessChunkJob}
     *
     * @param  array<int, array<string, mixed>>  $rowDescriptors  the job's descriptors ({@see stagingDescriptors()})
     */
    public function queuedStagingWriter(SolarisBatchRun $run, array $rowDescriptors, int $chunkOffset): StagingWriter
    {
        $identifierKey = $this->resolveIdentifierKey();
        $positionsByKey = $identifierKey !== '_index' && ! $this->inputRows instanceof PerRowSource ? [] : null;
        $sources = [];

        foreach (array_values($rowDescriptors) as $index => $descriptor) {
            $position = $chunkOffset + $index;
            $described = $descriptor[StagingWriter::SOURCE] ?? null;

            if (is_array($described)) {
                $sources[$position] = [
                    'source' => is_array($described['source'] ?? null) ? $described['source'] : null,
                    'type' => is_string($described['type'] ?? null) ? $described['type'] : null,
                    'key' => is_string($described['key'] ?? null) ? $described['key'] : null,
                ];
            }

            $key = $descriptor[$identifierKey] ?? null;
            if ($positionsByKey !== null && is_scalar($key)) {
                $positionsByKey[(string) $key] = $position;
            }
        }

        $last = $run->stagedRecords()->max('position');
        $columns = $run->meta['staging']['columns'] ?? null;

        return new StagingWriter(
            $run,
            $this->resolveSanitizers(),
            $positionsByKey,
            rowCount: max((int) $run->total, $chunkOffset + count($rowDescriptors), $last === null ? 0 : (int) $last + 1),
            contextColumns: $this->contextColumns(),
            columns: is_array($columns) ? array_values(array_map('strval', $columns)) : null,
            stagedSources: $sources,
        );
    }

    /**
     * The row terminal of a plain queued run's job on the generator the worker
     * rebuilt with its configurator ({@see fromQueuedRunConfig()}): its
     * destination (closures restored) and sanitizers, keyed on the run.
     *
     * @internal for {@see ProcessChunkJob}
     */
    public function queuedTerminal(SolarisBatchRun $run): RowTerminal
    {
        return $this->buildTerminal($run);
    }

    /**
     * The tools set with {@see tools()} (or restored by a configurator).
     *
     * @return ?iterable<mixed>
     */
    public function getTools(): ?iterable
    {
        return $this->tools;
    }

    /**
     * A refine turn on a staged run (spec 59): send the reviewer's general
     * message and every commented, non-excluded row — its input, current
     * proposed values and comment, as a `## Records` block keyed by its staged
     * id (`_row`) — and apply the AI's `records` / `failed` answer to those rows
     * ({@see StagedRowRefinement}). Call it on a generator configured like the
     * one that staged the run (prompt, schema, provider, sanitizers, tools);
     * `$options` brings its AI-call retries.
     *
     * The rows go in chunks of the staging call size (`perCall()` rows; one with
     * one call per row; all at once from scratch), each chunk one exchange in the
     * run's laravel/ai conversation with the refining user as participant (none
     * when nobody acts as a user: stateless), started on the first turn and its id stored on the run. Each
     * refine() call is one review turn: its number is kept in the run's
     * `meta.staging.turn` and stamped on the rows it changes (`changed_in_turn`).
     *
     * A failing AI call throws (an {@see AiException}, or a
     * {@see BatchGenerationException} for an answer without the batched shape);
     * chunks already applied stay applied, the rest keep their draft comments.
     *
     * @throws StagedRunException when the acting user (->forUser() or the signed-in one) may not review the run ({@see SolarisBatchRun::canReview()}), the run is not Staged, or no row is commented
     */
    public function refine(SolarisBatchRun $run, ?string $message = null, ?Inline $options = null): SolarisBatchRun
    {
        return $this->refineRows(
            $run,
            fn (HasMany $rows): HasMany => $rows->whereNotNull('draft_comment')->where('draft_comment', '!=', ''),
            StagedRunException::nothingToRefine(...),
            $message,
            null,
            $options,
        );
    }

    /**
     * A refine turn that applies one message to a set of rows (spec 64): the
     * review's "Apply to all rows" for the rows on its current tab. Each of the
     * given rows that belongs to the run and is not excluded is sent with the
     * message as its comment — after its draft when it has one, the draft then
     * moving to its history as usual — and the message is not sent again as the
     * turn's general message. Otherwise a normal {@see refine()} turn: same
     * chunks, conversation, turn number and outcome per row; the history entry
     * of every sent row is marked `scope: all`.
     *
     * The row ids may come from the client: ids of other runs, of excluded rows
     * or that are no ids at all are ignored.
     *
     * @param  array<int, mixed>  $rowIds  the staged rows' ids
     *
     * @throws StagedRunException when the acting user may not review the run, the run is not Staged, the message is blank or none of the rows can be sent
     */
    public function refineAll(SolarisBatchRun $run, array $rowIds, string $message, ?Inline $options = null): SolarisBatchRun
    {
        // A blank message sends nothing: no rows.
        $ids = trim($message) === '' ? [] : array_values(array_filter(
            $rowIds,
            fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)),
        ));

        return $this->refineRows(
            $run,
            fn (HasMany $rows): HasMany => $rows->whereIntegerInRaw('id', $ids),
            StagedRunException::nothingToApply(...),
            null,
            $message,
            $options,
        );
    }

    /**
     * One refine turn on the run's non-excluded rows `$scope` narrows to: the
     * general `$message`, or `$guidance` sent as each row's comment. The run's
     * files go with the first call of its conversation only, which laravel/ai
     * repeats from the history ({@see refineNeedsFiles()}).
     *
     * @param  Closure(HasMany<SolarisStagedRecord, SolarisBatchRun>): HasMany<SolarisStagedRecord, SolarisBatchRun>  $scope
     * @param  Closure(): StagedRunException  $nothingToSend
     */
    protected function refineRows(SolarisBatchRun $run, Closure $scope, Closure $nothingToSend, ?string $message, ?string $guidance, ?Inline $options): SolarisBatchRun
    {
        $this->ensureStagedFor($run);

        // The columns the run left out of its schema stay out, whatever this generator has.
        return $this->withFixedAttributesOf(
            $run,
            fn (): SolarisBatchRun => $this->refineStagedRows($run, $scope, $nothingToSend, $message, $guidance, $options),
        );
    }

    /**
     * {@see refineRows()}, with the run's fixed attributes in place.
     *
     * @param  Closure(HasMany<SolarisStagedRecord, SolarisBatchRun>): HasMany<SolarisStagedRecord, SolarisBatchRun>  $scope
     * @param  Closure(): StagedRunException  $nothingToSend
     */
    protected function refineStagedRows(SolarisBatchRun $run, Closure $scope, Closure $nothingToSend, ?string $message, ?string $guidance, ?Inline $options): SolarisBatchRun
    {
        $this->validateRun(queued: false, options: $options);

        $propertiesResolver = $this->resolveSingleCallSchemaResolver()
            ?? throw new InvalidArgumentException('AiGenerator: ->refine() needs the response schema the run was staged with: ->forModel() or ->schema().');

        $rows = $scope($run->stagedRecords())
            ->where('status', '!=', StagedRecordStatus::Excluded)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            throw $nothingToSend();
        }

        $this->runOptions = $options;

        $strict = $this->callOptions()->strictSchema === true;
        $rowProperties = $this->wrapFields($propertiesResolver);
        $schemaResolver = fn (JsonSchemaTypeFactory $schema): array => (new RecordsSchemaBuilder)->buildFromProperties(
            $schema,
            // A turn returns a row with all its fields: null empties one, as the reviewer asked.
            $strict ? StrictSchema::expectAll($rowProperties($schema)) : $rowProperties($schema),
            BatchPromptBuilder::ROW_KEY,
        );
        $envelopes = $this->fieldEnvelopes(nullIsNoAnswer: false);

        $columns = $this->schemaColumns($propertiesResolver);
        $required = $this->requiredColumns($propertiesResolver);
        $userInput = $this->resolveUserInput() ?: ($run->meta['userInput'] ?? []);
        $this->resumePreset($run, $userInput);
        // The conversation participant: the refining user (the stager, or a colleague
        // the run's configurator lets review — their turns are attributed to them in
        // the run's one conversation); none when nobody acts as a user (stateless).
        $user = $this->actingUser();
        $files = $this->refineFiles($run);
        $turn = (int) ($run->meta['staging']['turn'] ?? 0) + 1;
        $sanitizers = $this->resolveSanitizers();
        // `source` keeps the full input row (commit writes by it); the AI and the
        // prompt closure only see what the staging prompt showed: the context columns.
        $context = new BatchPromptBuilder(BatchPromptBuilder::ROW_KEY, $this->contextColumns());

        foreach ($rows->chunk($this->refineChunkSize()) as $chunk) {
            $records = $chunk->map(fn (SolarisStagedRecord $row): array => StagedRowRefinement::payload($row, $context, $guidance))->values()->all();
            $contextRows = $this->sourceRows() === null
                ? null
                : $chunk->map(fn (SolarisStagedRecord $row): array => $context->contextForRow($row->source ?? []))->values()->all();

            $instruction = $this->withMetadataPrompt(BatchPromptBuilder::refineInstruction($this->instruction(), $contextRows, $userInput));
            $prompt = BatchPromptBuilder::refineTurn($message, $records);

            // Decided outside the retried step: a retry carries the files its failed attempt carried.
            $sendFiles = $this->refineNeedsFiles($run, $user);

            $response = $this->withAiRetries(function () use ($instruction, $schemaResolver, $prompt, $records, $run, $user, $files, $sendFiles): StructuredAgentResponse {
                $agent = $this->makeAgent($instruction, $schemaResolver, conversational: true);
                $this->joinConversation($agent, $run->conversation_id, $user);

                return $this->callAgent($agent, $prompt, $sendFiles ? $files : [], $records, refinement: true);
            })();

            // Kept before the answer is parsed: the conversation moved on even if the answer is unusable.
            $run->conversation_id = $response->conversationId ?? $run->conversation_id;
            $callsWithFiles = $sendFiles ? 1 : (int) $run->meta['staging']['calls_with_files'] + 1;
            $run->meta = [...($run->meta ?? []), 'staging' => [...($run->meta['staging'] ?? []), 'turn' => $turn, 'calls_with_files' => $callsWithFiles]];
            // Only while the run is still in review: an approve / discard that took it
            // meanwhile wins, and this answer is not applied (the drafts stay).
            if (! $run->saveWhileStaged()) {
                $run->refresh();

                throw StagedRunException::notStaged($run);
            }

            SolarisPromptLogger::logResponse($response->toArray(), $response->conversationId);

            $answer = BatchResponse::fromArray($response->toArray());
            $metadata = null;

            if ($envelopes !== null) {
                [$answer, $metadata] = $envelopes->openResponse($answer, BatchPromptBuilder::ROW_KEY);
            }

            $failures = StagedRowRefinement::apply($chunk->all(), $answer, $turn, $sanitizers, now()->toIso8601String(), $columns, $required, $metadata, $guidance, $this->nullIsNoAnswer());

            // Per chunk: a later call may throw. The next one saves this instance's meta, so it needs them too.
            if ($failures !== []) {
                FailureReasons::record($run->id, $failures);
                $run->refresh();
            }
        }

        return $run;
    }

    /**
     * The files the run's comments are about (spec 69): those it was staged
     * with, whatever this generator has — an action rebuilds its generator
     * without them. The generator's own {@see attachments()} count only when the
     * config cannot say: it is unreadable, or it could not store the files and
     * leaves them to the configurator to restore (local attachments).
     *
     * @return array<int, File>
     */
    protected function refineFiles(SolarisBatchRun $run): array
    {
        try {
            $config = self::decryptStagedConfig($run);
        } catch (InvalidArgumentException|UnexpectedValueException) {
            return $this->attachments;
        }

        return in_array(StagedRunConfig::PART_ATTACHMENTS, $config->restoreParts, true)
            ? $this->attachments
            : self::configFiles($config);
    }

    /**
     * Whether the next refine call has to carry the files. laravel/ai adds them
     * again from the conversation's history, so only when that history lacks
     * them: there is no user (and so maybe no conversation), no conversation
     * yet, they were never sent in it, or the message that carried them has
     * dropped out of the {@see ConversationalSolarisAgent::MAX_MESSAGES} a
     * call includes — two per call since. laravel/ai also stores a failed turn
     * that completed tool steps, which is not counted here: after such failures
     * the files can drop out a few calls before they are sent again.
     */
    protected function refineNeedsFiles(SolarisBatchRun $run, ?Authenticatable $user): bool
    {
        $calls = $run->meta['staging']['calls_with_files'] ?? null;

        return $user === null
            || $run->conversation_id === null
            || $calls === null
            || (int) $calls * 2 > ConversationalSolarisAgent::MAX_MESSAGES;
    }

    /**
     * Approve a staged run (spec 59): write every `ready`, non-excluded staged row
     * through this generator's destination — {@see RecordWriter} for Create /
     * Update, {@see HandlerTerminal} for Handle (per row or bulk) — inline, as a
     * normal inline run would: write hooks, handler retries, collected results,
     * counters, problems, completion message, completion handlers and the
     * notification. Rows still `failed` are reported as failures with their
     * stored reason; excluded rows are skipped and are not failures. No AI call
     * is made and the staged values are written as stored (they were sanitized
     * when staged or refined). The staged rows are deleted afterwards and the
     * run ends `Completed` (`Failed` when the commit throws).
     *
     * Call it on a generator configured like the one that staged the run. A
     * model source row is re-fetched by its stored class and key (a row whose
     * model is gone fails); a one-call-per-row Handle run resolves its per-row
     * files again. Rows go in chunks of the staging call size, so a bulk
     * handler gets the chunks it would have got; each row keeps its staged
     * position as its run-wide index (a handler's RowResult index / key, a
     * collected result's index). `$options` brings the completion handlers,
     * failure report and completion message; without it the run's stored
     * completion handlers apply. The run data and the fixed attributes are what
     * the run started with, never this generator's {@see runData()} or
     * {@see Create::fixedAttributes()}.
     *
     * A run staged on the queue ({@see stageQueued()}) is approved on the queue
     * (spec 60): the same claim, then chunked commit jobs write the staged rows
     * through the destination of the generator each worker rebuilds from the run
     * ({@see fromStagedRun()}, configurator applied), and the run finishes like
     * a queued run — completion handlers, notification, failure report — with
     * its staged rows deleted ({@see FinalizeRun}). It returns the run right
     * away, `Processing` until the last job is done. A closure completion
     * message cannot run there and is refused before the claim.
     *
     * @throws StagedRunException when the acting user may not review the run, or the run is not (or no longer) Staged
     */
    public function commit(SolarisBatchRun $run, ?Inline $options = null): BatchSummary|SolarisBatchRun
    {
        $this->ensureStagedFor($run);

        if ($this->destination === null) {
            throw new InvalidArgumentException('AiGenerator: ->commit() needs the ->resultsTo(…) destination the run was staged with.');
        }

        // Before the claim, inline and queued: checks the fixed attributes it will write, not this generator's.
        $this->withFixedAttributesOf($run, fn () => $this->validateRun(queued: false, options: $options));

        if (($run->meta['staging']['mode'] ?? null) === self::STAGING_MODE_QUEUED) {
            return $this->commitQueued($run, $options);
        }

        $this->runOptions = $options;

        // Everything that can fail on configuration is built before the run is
        // claimed, so such an error leaves it Staged with nothing written.
        $meta = $run->meta ?? [];
        $terminal = $this->buildTerminal($run, sanitize: false);
        $completionHandlers = $options?->getCompletionHandlers() ?? ($meta['completionHandlers'] ?? []);
        $userInput = $this->resolveUserInput() ?: ($meta['userInput'] ?? []);
        $allowedTypes = $this->allowedSourceTypes($meta['staging']['source_types'] ?? []);

        if ($options !== null) {
            $meta['completionHandlers'] = $options->getCompletionHandlers();
            $meta['attach_failure_report'] = $options->attachesFailureReport();
        }
        $meta['staged_total'] = $run->total;
        $meta = FailureReasons::moveToStaging($meta);

        $this->claimStagedRun($run, ['status' => BatchRunStatus::Processing, 'meta' => $meta]);

        try {
            // Loaded once the run is claimed: an exclude or refine saved before the
            // claim counts; none can be saved after it (the run is no longer Staged).
            $staged = $run->stagedRecords()
                ->where('status', '!=', StagedRecordStatus::Excluded)
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            $run->update(['total' => $staged->count()]);
            $stagingReasons = FailureReasons::ofRun($run, FailureReasons::STAGING_META);

            $summary = (new InlineRunner)->runStaged(
                actionName: $this->sourceName,
                chunks: (function () use ($staged, $allowedTypes, $stagingReasons): Generator {
                    foreach ($staged->chunk($this->refineChunkSize()) as $chunk) {
                        yield $this->stagedChunk($chunk->values()->all(), $allowedTypes, $stagingReasons);

                        // Resumed once the runner wrote and recorded the chunk: a commit
                        // that throws later keeps exactly the rows it did not write.
                        SolarisStagedRecord::query()->whereKey($chunk->modelKeys())->delete();
                    }
                })(),
                terminal: $terminal,
                run: $run,
                completionHandlers: $completionHandlers,
                userInput: $userInput,
                completionMessage: $options?->getCompletionMessage(),
                runData: $this->runDataOf($run),
            );
        } catch (Throwable $e) {
            $run->markCompleted(BatchRunStatus::Failed);

            throw $e;
        }

        $run->stagedRecords()->delete();

        return $summary;
    }

    /**
     * Approve a queued-staged run on the queue ({@see commit()}). Everything that
     * can fail on configuration — a closure completion message, a run the
     * workers cannot rebuild — fails before the claim, leaving the run Staged.
     * The rows to write are fixed at the claim (excluded ones left out); `total`
     * becomes their count, the staged count goes to `meta.staged_total`, and
     * `meta.staging.committing` marks the run for its commit jobs. A dispatch
     * that throws fails the run (staged rows kept, spec 59).
     *
     * @throws InvalidArgumentException|StagedRunException
     */
    protected function commitQueued(SolarisBatchRun $run, ?Inline $options): SolarisBatchRun
    {
        $message = $options?->getCompletionMessage();

        if ($message instanceof Closure) {
            throw new InvalidArgumentException('AiGenerator: a review staged on the queue is approved on the queue, where a closure completion message cannot run; use a class implementing '.CompletionMessage::class.'.');
        }

        // The workers rebuild the generator from the run: a run they could not rebuild is not claimed.
        $config = self::decryptStagedConfig($run);
        $worker = AiGenerator::fromStagedRun($run);

        $meta = $run->meta ?? [];

        if ($options !== null) {
            $meta['completionHandlers'] = $options->getCompletionHandlers();
            $meta['attach_failure_report'] = $options->attachesFailureReport();
        }

        if ($message !== null) {
            $meta['completionMessage'] = $message;
        }

        $meta['staged_total'] = $run->total;
        $meta = FailureReasons::moveToStaging($meta);
        // The approver hears how the writing ended too (the run's user may be someone else).
        $approver = $this->actingUser()?->getAuthIdentifier();
        $meta['staging'] = [
            ...($meta['staging'] ?? []),
            'committing' => true,
            'approved_by' => is_int($approver) || is_string($approver) ? (string) $approver : null,
        ];

        $this->claimStagedRun($run, ['status' => BatchRunStatus::Processing, 'meta' => $meta]);

        try {
            // Fixed once the run is claimed: no exclude can be saved after it (the run is no longer Staged).
            $ids = $run->stagedRecords()
                ->where('status', '!=', StagedRecordStatus::Excluded)
                ->orderBy('position')
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $run->update(['total' => count($ids)]);

            // The workers chunk by the stored config's call size (the staging one), not this caller's.
            $chunkSize = $worker->refineChunkSize();
            $perJob = $chunkSize >= self::COMMIT_ROWS_PER_JOB ? $chunkSize : $chunkSize * intdiv(self::COMMIT_ROWS_PER_JOB, $chunkSize);

            $jobs = array_map(
                fn (array $slice): CommitStagedChunkJob => new CommitStagedChunkJob($run->id, $slice),
                array_chunk($ids, max(1, $perJob)),
            );

            (new QueuedRunner)->dispatchCommit($run, $config->run, $jobs);
        } catch (Throwable $e) {
            $run->markCompleted(BatchRunStatus::Failed);

            throw $e;
        }

        return $run->refresh();
    }

    /**
     * One queued commit job's slice (spec 60), on the generator the worker
     * rebuilt from the run: the given staged rows of this run — fixed at the
     * claim, so not filtered again — in chunks of the staging call size,
     * written as stored through the destination: the same rows, failures and
     * identifiers as the inline {@see commit()}. Each chunk's staged rows are
     * deleted once it is written and recorded. When a chunk throws, the rows
     * not yet recorded are recorded as failed (`job failed: …`) and stay
     * staged, and the throw is passed on.
     *
     * @internal for {@see CommitStagedChunkJob}
     *
     * @param  array<int, int>  $stagedIds
     */
    public function commitStagedSlice(SolarisBatchRun $run, array $stagedIds, BatchSink $sink): void
    {
        $staged = $run->stagedRecords()
            ->whereKey($stagedIds)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $recorded = 0;

        try {
            $terminal = $this->buildTerminal($run, sanitize: false);
            $allowedTypes = $this->allowedSourceTypes($run->meta['staging']['source_types'] ?? []);
            $stagingReasons = FailureReasons::ofRun($run, FailureReasons::STAGING_META);

            // writeReconciled() never calls the response closure; it is only required by the constructor.
            $processor = new BatchProcessor('_index', static fn (): never => throw new LogicException('A queued commit makes no AI call.'), $terminal, $sink);

            foreach ($staged->chunk($this->refineChunkSize()) as $chunk) {
                [$rows, $failures] = $this->stagedChunk($chunk->values()->all(), $allowedTypes, $stagingReasons);
                $sink->record($processor->writeReconciled($rows, $failures));
                $recorded += $chunk->count();

                SolarisStagedRecord::query()->whereKey($chunk->modelKeys())->delete();
            }
        } catch (Throwable $e) {
            $sink->record(new BatchOutcome(0, $staged->slice($recorded)->values()->map(
                fn (SolarisStagedRecord $row): FailedRecord => new FailedRecord(
                    // Not re-fetched: an update row keeps the key it was staged with.
                    $this->destination instanceof Update && $row->sourceIdentity() !== null ? $row->sourceIdentity()[1] : $this->stagedIdentifier($row, null),
                    'job failed: '.$e->getMessage(),
                    $row->source,
                    isError: true,
                ),
            )->all()));

            throw $e;
        }
    }

    /**
     * Discard a staged run (spec 59): nothing is written, its review files and
     * staged rows are deleted, and it ends `Discarded` with `finished_at` set (so
     * it is pruned with the other finished runs).
     *
     * @throws StagedRunException when the acting user is not the run's user, or the run is not (or no longer) Staged
     */
    public function discard(SolarisBatchRun $run): void
    {
        $this->ensureStagedFor($run);

        $this->claimStagedRun($run, ['status' => BatchRunStatus::Discarded, 'finished_at' => now()]);
        $run->releaseReviewFiles();

        $run->stagedRecords()->delete();
    }

    /** The user a review step acts as: the one passed to {@see forUser()}, else the signed-in one. */
    protected function actingUser(): ?Authenticatable
    {
        return $this->hasUser ? $this->user : auth()->user();
    }

    /**
     * @throws StagedRunException when the acting user may not review the run ({@see SolarisBatchRun::canReview()}), or the run is not Staged
     */
    protected function ensureStagedFor(SolarisBatchRun $run): void
    {
        $run->ensureActingUser($this->actingUser());

        if ($run->status !== BatchRunStatus::Staged) {
            throw StagedRunException::notStaged($run);
        }
    }

    /**
     * Move a run out of `Staged` only if it still is — one conditional update,
     * so a second approve / discard (another tab, a double click) is refused
     * instead of writing the rows twice.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws StagedRunException
     */
    protected function claimStagedRun(SolarisBatchRun $run, array $attributes): void
    {
        $run->fill($attributes);

        if (! $run->saveWhileStaged()) {
            $run->refresh();

            throw StagedRunException::notStaged($run);
        }
    }

    /**
     * One commit chunk: the rows to write — [identifier, input, staged values,
     * position, row files] — and the rows that fail (still `failed` when staged,
     * a source type that is not allowed, a source model that no longer exists,
     * per-row files that fail to resolve). The identifier is the primary key on
     * an Update run (the model's, or the array row's — as a live update run has
     * it), the staged position otherwise.
     *
     * @param  array<int, SolarisStagedRecord>  $chunk
     * @param  array<string, class-string<Model>>  $allowedTypes  source type => model class ({@see allowedSourceTypes()})
     * @param  FailureReasons  $stagingReasons  why the staged rows failed
     * @return array{0: array<int, array{0: mixed, 1: array<string, mixed>|Model|null, 2: array<string, mixed>, 3: int, 4: array<int, File>, 5: array<string, array<string, mixed>>}>, 1: array<int, FailedRecord>}
     */
    protected function stagedChunk(array $chunk, array $allowedTypes, FailureReasons $stagingReasons): array
    {
        $models = $this->refetchStagedSources($chunk, $allowedTypes);
        $resolver = $this->destination instanceof Handle && $this->inputRows instanceof PerRowSource
            ? $this->inputRows->getAttachmentsResolver()
            : null;

        $rows = [];
        $failures = [];

        foreach ($chunk as $staged) {
            $source = $staged->source;
            $identity = $staged->sourceIdentity();
            $input = $identity === null ? $source : ($models[$identity[0]][$identity[1]] ?? null);
            $identifier = $this->stagedIdentifier($staged, $input);

            if ($staged->status === StagedRecordStatus::Failed) {
                $failures[] = $stagingReasons->failedRecord($staged, $identifier, $input ?? $source);

                continue;
            }

            if ($identity !== null && ! isset($allowedTypes[$identity[0]])) {
                $failures[] = new FailedRecord($identifier, 'source type not allowed: '.$identity[0], $source);

                continue;
            }

            if ($identity !== null && $input === null) {
                $failures[] = new FailedRecord($identifier, 'source record no longer exists: '.$identity[0].' '.$identity[1], $source);

                continue;
            }

            try {
                $files = $resolver === null || $input === null ? [] : $this->normalizeRowFiles($resolver($input));
            } catch (Throwable $e) {
                $failures[] = new FailedRecord($identifier, 'attachments error: '.$e->getMessage(), $input, isError: true);

                continue;
            }

            $rows[] = [$identifier, $input, $staged->proposed ?? [], $staged->position, $files, $staged->metadata ?? []];
        }

        return [$rows, $failures];
    }

    /**
     * @param  array<string, mixed>|Model|null  $input
     */
    protected function stagedIdentifier(SolarisStagedRecord $staged, array|Model|null $input): mixed
    {
        if (! $this->destination instanceof Update) {
            return $staged->position;
        }

        return $input instanceof Model
            ? $input->getKey()
            : ($staged->source[$this->resolveIdentifierKey()] ?? $staged->position);
    }

    /**
     * The source types a commit may re-fetch, as type => model class: the
     * classes the run's model rows had when staged (`meta.staging.source_types`)
     * and the generator's own model class, each resolved through the morph map.
     * An Update run only ever writes its own model class. Anything else — a
     * class that is not a model, an unknown morph alias — is left out, and a row
     * claiming it fails.
     *
     * @param  array<int, mixed>  $stagedTypes
     * @return array<string, class-string<Model>>
     */
    protected function allowedSourceTypes(array $stagedTypes): array
    {
        $types = array_values(array_filter($stagedTypes, 'is_string'));

        if ($this->modelClass !== null) {
            $types[] = $this->modelClass;
            $types[] = (new ($this->modelClass)())->getMorphClass();
        }

        $allowed = [];
        foreach (array_unique($types) as $type) {
            $class = Relation::getMorphedModel($type) ?? $type;

            if (! is_subclass_of($class, Model::class)) {
                continue;
            }

            if ($this->destination instanceof Update && $this->modelClass !== null && ! is_a($class, $this->modelClass, true)) {
                continue;
            }

            $allowed[$type] = $class;
        }

        return $allowed;
    }

    /**
     * The chunk's allowed model source rows, fresh from the database — one
     * query per source type — as [source type => [key => model]].
     *
     * @param  array<int, SolarisStagedRecord>  $chunk
     * @param  array<string, class-string<Model>>  $allowedTypes
     * @return array<string, array<string, Model>>
     */
    protected function refetchStagedSources(array $chunk, array $allowedTypes): array
    {
        $keysByType = [];
        foreach ($chunk as $staged) {
            $identity = $staged->sourceIdentity();

            if ($identity !== null && isset($allowedTypes[$identity[0]])) {
                $keysByType[$identity[0]][] = $identity[1];
            }
        }

        $models = [];
        foreach ($keysByType as $type => $keys) {
            foreach ((new $allowedTypes[$type])->newQuery()->whereKey($keys)->get() as $model) {
                $models[$type][(string) $model->getKey()] = $model;
            }
        }

        return $models;
    }

    /**
     * @param  Closure(JsonSchemaTypeFactory): array<string, Type>  $propertiesResolver
     * @return array<int, string>
     */
    protected function schemaColumns(Closure $propertiesResolver): array
    {
        return array_map('strval', array_keys($propertiesResolver(new JsonSchemaTypeFactory)));
    }

    /**
     * The response schema's required fields (non-nullable model columns, or what
     * a ->schema() closure marks required).
     *
     * @param  Closure(JsonSchemaTypeFactory): array<string, Type>  $propertiesResolver
     * @return array<int, string>
     */
    protected function requiredColumns(Closure $propertiesResolver): array
    {
        $schema = new JsonSchemaTypeFactory;
        $required = $schema->object($propertiesResolver($schema))->toArray()['required'] ?? [];

        return array_values(array_map('strval', is_array($required) ? $required : []));
    }

    /**
     * Rows per refine call: as many as one staging call had — `perCall()` rows,
     * one with one call per row, all of them on a from-scratch run.
     */
    protected function refineChunkSize(): int
    {
        return match (true) {
            $this->inputRows instanceof SourceRows => $this->inputRows->getPerCall(),
            $this->inputRows instanceof PerRowSource => 1,
            default => PHP_INT_MAX,
        };
    }

    /**
     * Generate the rows into the run's staging writer: from scratch, one call
     * per row, or the batched records loop.
     *
     * @param  array<int, array<string, mixed>|Model>|null  $rows
     * @param  array<int, string>  $columns  the response schema's fields; a staged row keeps only these
     */
    protected function stageRows(SolarisBatchRun $run, ?array $rows, array $columns): void
    {
        $writer = $this->buildStagingWriter($run, $rows, $columns);
        $envelopes = $this->fieldEnvelopes();
        $guard = $this->contextGuard();
        $processor = fn (Closure $generateResponse): BatchProcessor => new BatchProcessor($this->resolveIdentifierKey(), $generateResponse, $writer, $writer, $envelopes, $guard);

        if ($rows === null) {
            $generateResponse = $this->withAiRetries($this->buildFromScratchResponseGenerator());
            $writer->record($processor($generateResponse)->writeAll($generateResponse([])));
        } elseif ($this->inputRows instanceof PerRowSource) {
            $this->stageEach($processor, $this->inputRows, $rows);
        } else {
            $processor($this->withAiRetries($this->buildBatchResponseGenerator()))->process($rows, $this->perCall());
        }
    }

    /**
     * One call per row into the staging writer, as {@see runEach()} does into the destination.
     *
     * @param  Closure(Closure): BatchProcessor  $processor
     * @param  array<int, array<string, mixed>|Model>  $rows
     */
    protected function stageEach(Closure $processor, PerRowSource $source, array $rows): void
    {
        $resolver = $source->getAttachmentsResolver();
        $promptBuilder = new BatchPromptBuilder($this->resolveIdentifierKey(), $this->contextColumns());
        $userInput = $this->resolveUserInput();

        // processEach() never calls the batched response closure; it is only required by the constructor.
        $processor(static fn (): never => throw new LogicException('stageInline() makes no batched AI call in one-call-per-row mode.'))->processEach(
            $rows,
            fn (array|Model $row): array => $resolver === null ? [] : $this->normalizeRowFiles($resolver($row)),
            $this->withAiRetries($this->buildRowCaller()),
            renderPrompt: fn (array|Model $row): string => $this->withMetadataPrompt($promptBuilder->buildSingle($this->instruction(), $row, $userInput)),
        );
    }

    /**
     * The staging terminal for a run. A batched update echoes primary keys, so its
     * rows are placed through a key => position map; every other mode hands the
     * writer run-wide positions.
     *
     * @param  array<int, array<string, mixed>|Model>|null  $rows
     * @param  array<int, string>  $columns  the response schema's fields
     */
    protected function buildStagingWriter(SolarisBatchRun $run, ?array $rows, array $columns): StagingWriter
    {
        $positionsByKey = null;
        $identifierKey = $this->resolveIdentifierKey();

        if ($rows !== null && $identifierKey !== '_index' && ! $this->inputRows instanceof PerRowSource) {
            $positionsByKey = [];
            foreach ($rows as $position => $row) {
                $key = $row instanceof Model ? $row->getKey() : ($row[$identifierKey] ?? null);

                if ($key !== null) {
                    $positionsByKey[(string) $key] = $position;
                }
            }
        }

        return new StagingWriter(
            $run,
            $this->resolveSanitizers(),
            $positionsByKey,
            rowCount: $rows === null ? 0 : count($rows),
            contextColumns: $this->contextColumns(),
            columns: $columns,
        );
    }

    /**
     * What the review needs to render a staged run without this generator:
     * `columns` — the response schema's field names, in schema order — and
     * `source_types` — the morph classes of the model source rows, the only
     * types (besides the generator's model class) a commit re-fetches. Each
     * model row keeps its own type and key in its `source_type` / `source_key`.
     * With fixed attributes, `fixed_attributes` notes that the run has them, so
     * they are missed when the stored config cannot be read ({@see fixedAttributesOf()}).
     *
     * @param  array<int, array<string, mixed>|Model>|null  $rows
     * @return array{columns: array<int, string>, source_types: array<int, string>, identified_by: string, fixed_attributes?: true, labels?: array<string, string>}
     */
    protected function stagingMeta(?array $rows): array
    {
        $schemaResolver = $this->resolveSingleCallSchemaResolver();

        $types = [];
        foreach ($rows ?? [] as $row) {
            if ($row instanceof Model) {
                $types[$row->getMorphClass()] = true;
            }
        }

        return [
            'columns' => $schemaResolver === null ? [] : $this->schemaColumns($schemaResolver),
            'source_types' => array_map('strval', array_keys($types)),
            // What a commit's problem identifiers are ({@see stagedIdentifier()}): the run-wide
            // row position, or an Update's record key — so a screen can number them like the review.
            'identified_by' => $this->destination instanceof Update ? self::IDENTIFIED_BY_KEY : self::IDENTIFIED_BY_POSITION,
            ...($this->fixedAttributes() === [] ? [] : ['fixed_attributes' => true]),
            ...($this->fieldLabels === [] ? [] : ['labels' => $this->fieldLabels]),
        ];
    }

    // ── Rebuilding from a staged run (spec 60) ───────────────────

    /**
     * Rebuild the generator a run was staged with from the config stored on it,
     * without the original instance — for the review page and the queue: the
     * resolved prompt, the schema (`forModel()` or the resolved `->schema()`),
     * the destination (Create / Update / a Handle class handler, with class
     * hooks, retries and result collection), class sanitizers, provider, model,
     * timeout, generation options, run-level attachments and the rows mode
     * (rows per call, one call per row, context columns, from-scratch count)
     * with the run's user input over an empty source (refine and commit read
     * the staged rows). The configurator registered with {@see reviewUsing()}
     * then gets the generator to restore the rest (tools, closures).
     *
     * Not restored: the acting user (`forUser()`) and the Livewire component;
     * the run's inline options come from {@see stagedRunOptions()}.
     *
     * @throws InvalidArgumentException when the run has no stored config, needs a configurator it has not got, or the configurator does not restore the destination
     */
    public static function fromStagedRun(SolarisBatchRun $run): static
    {
        $review = $run->meta['review'] ?? null;

        if (! is_array($review)) {
            throw new InvalidArgumentException("AiGenerator: run {$run->id} has no stored generator config; only a run staged with ->stageInline() or ->stageQueued() can be rebuilt.");
        }

        // A config that could not be stored leaves only the blockers to report.
        if (($review['config'] ?? null) === null) {
            self::assertRebuildable([], array_values(array_map('strval', (array) ($review['blockers'] ?? []))), null);
        }

        $config = self::decryptStagedConfig($run);

        // The encrypted copy decides; a plain meta copy that differs was changed after staging.
        if (($review['configurator'] ?? null) !== $config->configurator) {
            throw new InvalidArgumentException("AiGenerator: the configurator in run {$run->id}'s meta does not match the one it was staged with; refusing to rebuild it.");
        }

        $configurator = $config->configurator === null ? null : self::validateConfigurator($config->configurator);

        self::assertRebuildable($config->restore, $config->blockers, $configurator);

        return static::rebuildFrom($config, $run, $configurator, (array) ($run->meta['userInput'] ?? []), queued: false);
    }

    /**
     * The generator of a plain queued run with a {@see reviewUsing()}
     * configurator, rebuilt on the worker from the job's encrypted config
     * ({@see BatchRunConfig::$rebuildConfig}) with the configurator applied —
     * for its tools, sanitizers and destination (closures restored). The job
     * itself carries the prompts, rows, files and user input (the trusted copy,
     * not the run's meta).
     *
     * @internal for {@see ProcessChunkJob}
     *
     * @param  array<string, mixed>  $userInput  the job's copy ({@see BatchRunConfig::$userInput})
     *
     * @throws InvalidArgumentException when the config cannot be read, belongs to another run, has no (valid) configurator, or the configurator does not restore the destination
     */
    public static function fromQueuedRunConfig(SolarisBatchRun $run, string $encrypted, array $userInput = []): static
    {
        $config = self::decryptConfig($encrypted, $run->id);

        if ($config->configurator === null) {
            throw new InvalidArgumentException("AiGenerator: the rebuild config of queued run {$run->id} has no configurator; refusing to rebuild it.");
        }

        return static::rebuildFrom($config, $run, self::validateConfigurator($config->configurator), $userInput, queued: true);
    }

    /**
     * Rebuild from the stored config, apply the configurator, then refuse a
     * generator that is missing something the original had and the config could
     * not carry ({@see assertRestored()}). `$queued`: a plain queued job, which
     * carries its own prompts and files, so those need not be restored.
     *
     * @param  class-string<StagedRunConfigurator>|null  $configurator
     * @param  array<string, mixed>  $userInput
     */
    protected static function rebuildFrom(StagedRunConfig $config, SolarisBatchRun $run, ?string $configurator, array $userInput, bool $queued): static
    {
        $generator = new static;
        $generator->applyStagedConfig($config, $userInput);
        $generator->reviewConfigurator = $configurator;

        if ($configurator !== null) {
            $configured = app($configurator)->configure($generator, $run);

            if (! $configured instanceof static) {
                throw new UnexpectedValueException("AiGenerator: {$configurator}::configure() must return the ".static::class.' it was given (or one like it); got '.get_debug_type($configured).'.');
            }

            $generator = $configured;
        }

        if ($generator->destination === null) {
            throw new InvalidArgumentException('AiGenerator: run '.$run->id.' was staged with a destination its stored config cannot carry; '.($configurator ?? 'its configurator').'::configure() must restore it with ->resultsTo().');
        }

        // A configurator may return a generator or destination of its own; these are what the run started with.
        $generator->runData = $config->run->runData;
        $generator->storedFixedAttributes = $config->run->fixedAttributes;

        $generator->assertRestored($config, $run, $configurator, $queued);

        return $generator;
    }

    /**
     * Fail closed (spec 60): the rebuilt generator must write where the original
     * did — the same destination type, a per-row or per-chunk handler alike —
     * and have back every part the stored config left out: each closure
     * sanitizer (by field, or the default one), handler, retryWhen, write hooks
     * and tools; for the review page and a staged rebuild also a closure prompt
     * over the rows and local attachments. A forgotten sanitizer would
     * otherwise write unsanitised values.
     *
     * @param  class-string<StagedRunConfigurator>|null  $configurator
     *
     * @throws InvalidArgumentException naming what is missing
     */
    protected function assertRestored(StagedRunConfig $config, SolarisBatchRun $run, ?string $configurator, bool $queued): void
    {
        $who = ($configurator ?? 'its configurator').'::configure()';
        $destination = $this->destination;
        $perChunk = $destination instanceof Handle && $destination->isPerChunk();

        if ($this->writeTerminal() !== $config->run->writeTerminal || $perChunk !== $config->run->handlerPerChunk) {
            throw new InvalidArgumentException("AiGenerator: {$who} restored a different destination than run {$run->id} was started with (".self::describeDestination($config->run->writeTerminal, $config->run->handlerPerChunk).' expected, got '.self::describeDestination($this->writeTerminal(), $perChunk).'); refusing to rebuild it.');
        }

        $missing = [];

        foreach ($config->restoreSanitizers as $field) {
            $restored = $field === StagedRunConfig::DEFAULT_SANITIZER ? $this->sanitizer !== null : isset($this->fieldSanitizers[$field]);

            if (! $restored) {
                $missing[] = $field === StagedRunConfig::DEFAULT_SANITIZER ? 'the default sanitizer' : "a sanitizer for {$field}";
            }
        }

        $handle = $destination instanceof Handle ? $destination : null;
        $write = $this->writeDestination();

        foreach ($config->restoreParts as $part) {
            if ($queued && in_array($part, StagedRunConfig::STAGED_ONLY_PARTS, true)) {
                continue;
            }

            [$restored, $label] = match ($part) {
                StagedRunConfig::PART_HANDLER => [$handle !== null, 'the handler'],
                StagedRunConfig::PART_RETRY_WHEN => [$handle?->getRetryWhen() !== null, 'the retryWhen'],
                StagedRunConfig::PART_AFTER_WRITTEN => [$write?->getAfterWritten() !== null, 'the afterWritten hook'],
                StagedRunConfig::PART_AFTER_CHUNK_WRITTEN => [$write?->getAfterChunkWritten() !== null, 'the afterChunkWritten hook'],
                StagedRunConfig::PART_TOOLS => [self::hasTools($this->tools), 'tools'],
                StagedRunConfig::PART_FIELD_METADATA => [$this->fieldMetadata !== null, 'the fieldMetadata'],
                StagedRunConfig::PART_PROMPT => [$this->prompt !== '' || $this->preset !== null, 'the prompt'],
                StagedRunConfig::PART_ATTACHMENTS => [$this->attachments !== [], 'the attachments'],
                default => [false, $part],
            };

            if (! $restored) {
                $missing[] = $label;
            }
        }

        if ($missing !== []) {
            throw new InvalidArgumentException("AiGenerator: {$who} did not restore ".implode(', ', $missing)." on run {$run->id}; refusing to rebuild it without them.");
        }
    }

    protected static function describeDestination(?string $writeTerminal, bool $perChunk): string
    {
        return $writeTerminal ?? ($perChunk ? 'a per-chunk Handle' : 'a per-row Handle');
    }

    /** @param  ?iterable<mixed>  $tools */
    protected static function hasTools(?iterable $tools): bool
    {
        return $tools !== null && (! is_countable($tools) || count($tools) > 0);
    }

    /**
     * Machine-readable {@see rebuildGaps()} `restore`: the parts and closure
     * sanitizers {@see assertRestored()} checks after configure().
     *
     * @return array{parts: array<int, string>, sanitizers: array<int, string>}
     */
    protected function restoreRequirements(): array
    {
        $parts = [];
        $destination = $this->destination;

        if ($destination instanceof Handle) {
            if ($destination->getHandler() instanceof Closure) {
                $parts[] = StagedRunConfig::PART_HANDLER;
            }

            if ($destination->getRetryWhen() instanceof Closure) {
                $parts[] = StagedRunConfig::PART_RETRY_WHEN;
            }
        } elseif ($destination !== null) {
            if ($destination->getAfterWritten() instanceof Closure) {
                $parts[] = StagedRunConfig::PART_AFTER_WRITTEN;
            }

            if ($destination->getAfterChunkWritten() instanceof Closure) {
                $parts[] = StagedRunConfig::PART_AFTER_CHUNK_WRITTEN;
            }
        }

        if (self::hasTools($this->tools)) {
            $parts[] = StagedRunConfig::PART_TOOLS;
        }

        if ($this->fieldMetadata instanceof ClosureFieldMetadata) {
            $parts[] = StagedRunConfig::PART_FIELD_METADATA;
        }

        if ($this->prompt instanceof Closure && $this->sourceRows() !== null) {
            $parts[] = StagedRunConfig::PART_PROMPT;
        }

        if ($this->storableAttachments() === null) {
            $parts[] = StagedRunConfig::PART_ATTACHMENTS;
        }

        $sanitizers = [];

        if ($this->sanitizer !== null && ! (new SanitizerExecutor(SanitizerExecutor::wrap($this->sanitizer)))->isSerializable()) {
            $sanitizers[] = StagedRunConfig::DEFAULT_SANITIZER;
        }

        foreach ($this->fieldSanitizers as $field => $sanitizer) {
            if (! (new SanitizerExecutor(null, [$field => SanitizerExecutor::wrap($sanitizer)]))->isSerializable()) {
                $sanitizers[] = (string) $field;
            }
        }

        return ['parts' => $parts, 'sanitizers' => $sanitizers];
    }

    /**
     * The configurator a run was staged with, read from its encrypted config —
     * the trusted copy the access policy ({@see SolarisBatchRun::canReview()})
     * uses, without rebuilding the generator. `meta.review.configurator` is only
     * a hint for listings. Null when the run records no configurator (the
     * default stager-only rule then applies, even when its config cannot be read).
     *
     * Fails closed: it throws when the meta names a configurator but the config
     * is missing or cannot be read (rotated key, garbage, stored on another run),
     * and when the meta copy differs from the encrypted one.
     *
     * @return class-string<StagedRunConfigurator>|null
     *
     * @throws InvalidArgumentException when the configurator cannot be trusted
     */
    public static function stagedReviewConfigurator(SolarisBatchRun $run): ?string
    {
        $review = $run->meta['review'] ?? null;

        if (! is_array($review)) {
            return null;
        }

        $hint = $review['configurator'] ?? null;

        try {
            $config = self::decryptStagedConfig($run);
        } catch (InvalidArgumentException|UnexpectedValueException $e) {
            if ($hint === null) {
                return null;
            }

            throw new InvalidArgumentException("AiGenerator: run {$run->id} was staged with a configurator, but its stored config cannot be read; refusing to trust it.", 0, $e);
        }

        if ($hint !== $config->configurator) {
            throw new InvalidArgumentException("AiGenerator: the configurator in run {$run->id}'s meta does not match the one it was staged with.");
        }

        return $config->configurator === null ? null : self::validateConfigurator($config->configurator);
    }

    /**
     * The Filament tenant a run was staged in ({@see StagedRunTenant}), from
     * its encrypted config — the trusted copy; `meta.review.tenant` is only a
     * hint for queries. Null when it was staged outside a tenant (or the run
     * records no review config and no tenant hint).
     *
     * Fails closed: it throws when the hint names a tenant but the config
     * cannot be read, and when the hint differs from the encrypted copy.
     *
     * @return array{type: string, key: string}|null
     *
     * @throws InvalidArgumentException when the tenant cannot be trusted
     */
    public static function stagedReviewTenant(SolarisBatchRun $run): ?array
    {
        $review = $run->meta['review'] ?? null;
        $hint = is_array($review) ? StagedRunTenant::normalize($review['tenant'] ?? null) : null;

        try {
            $config = self::decryptStagedConfig($run);
        } catch (InvalidArgumentException|UnexpectedValueException $e) {
            if ($hint === null) {
                return null;
            }

            throw new InvalidArgumentException("AiGenerator: run {$run->id} was staged in a tenant, but its stored config cannot be read; refusing to trust it.", 0, $e);
        }

        $tenant = StagedRunTenant::normalize($config->tenant);

        if ($hint !== $tenant) {
            throw new InvalidArgumentException("AiGenerator: the tenant in run {$run->id}'s meta does not match the one it was staged in.");
        }

        return $tenant;
    }

    /**
     * The run-level files of a staged run (spec 69), from its encrypted config —
     * never from plain `meta`, as they are shown to the reviewer. Empty when it
     * had none or the config cannot be read.
     *
     * @return list<File>
     */
    public static function stagedFiles(SolarisBatchRun $run): array
    {
        try {
            return self::configFiles(self::decryptStagedConfig($run));
        } catch (InvalidArgumentException|UnexpectedValueException) {
            return [];
        }
    }

    /**
     * Take the run-level files out of a staged run's encrypted config, which
     * stays readable for the access policy and the review pages. This also drops
     * the contents a run staged on 0.5 still holds. Does nothing when it has no
     * files or cannot be read. Only changes `$run`; the caller saves it.
     *
     * @internal for {@see SolarisBatchRun::releaseReviewFiles()}
     */
    public static function dropStagedFiles(SolarisBatchRun $run): void
    {
        try {
            $config = self::decryptStagedConfig($run);
        } catch (InvalidArgumentException|UnexpectedValueException) {
            return;
        }

        if ($config->attachments === []) {
            return;
        }

        $meta = $run->meta ?? [];
        $meta['review']['config'] = Crypt::encrypt($config->withoutAttachments());
        $run->meta = $meta;
    }

    /**
     * @return list<File>
     */
    protected static function configFiles(StagedRunConfig $config): array
    {
        return array_values(array_filter(array_map(
            static fn (array $data): ?File => File::fromArray($data),
            $config->attachments,
        )));
    }

    /**
     * The field metadata a run was staged with (spec 61), from its encrypted
     * config — for the review's badges and Needs attention tab. Null when it
     * had none, a closure one (not stored), or the config cannot be read.
     */
    public static function stagedFieldMetadata(SolarisBatchRun $run): ?FieldMetadata
    {
        return self::storedConfigOf($run)?->fieldMetadata;
    }

    /**
     * How many AI calls a refine turn on `$rows` rows of a staged run makes
     * (spec 64): one per `perCall()` rows, one per row with one call per row,
     * one on a from-scratch run — {@see refineChunkSize()}, read from the run's
     * encrypted config. Null when the config cannot be read.
     */
    public static function stagedRefineCalls(SolarisBatchRun $run, int $rows): ?int
    {
        try {
            $config = self::decryptStagedConfig($run);
        } catch (InvalidArgumentException|UnexpectedValueException) {
            return null;
        }

        if ($rows <= 0) {
            return 0;
        }

        return match ($config->rowsMode) {
            StagedRunConfig::ROWS_SCRATCH, StagedRunConfig::ROWS_EXTRACT => 1,
            StagedRunConfig::ROWS_PER_ROW => $rows,
            default => (int) ceil($rows / max(1, $config->perCall)),
        };
    }

    /**
     * The hand editor of a staged run's rows (spec 63), from its encrypted
     * config: the response schema it was staged with (the stored `->schema()`
     * properties, or the `->forModel()` columns) and its sanitizers. Closure
     * sanitizers are not stored: only the run's configurator can put them back
     * ({@see fromStagedRun()}, on save); without one the editor cannot save.
     * Null when the config cannot be read or holds no schema.
     */
    public static function stagedRowEditor(SolarisBatchRun $run): ?StagedRowEditor
    {
        try {
            $config = self::decryptStagedConfig($run);
        } catch (InvalidArgumentException|UnexpectedValueException) {
            return null;
        }

        $batch = $config->run;

        if ($batch->customSchema !== null) {
            $properties = $batch->customSchema;
        } elseif ($batch->modelClass !== null) {
            $properties = (new ModelSchemaResolver)->resolve(
                new JsonSchemaTypeFactory,
                $batch->modelClass,
                $batch->onlyColumns,
                $batch->exceptColumns,
                $batch->columnHints,
                $batch->columnEnums,
            );
        } else {
            return null;
        }

        if ($config->restoreSanitizers !== []) {
            return StagedRowEditor::fromSchema(
                $properties,
                static fn (): ?SanitizerExecutor => static::fromStagedRun($run)->resolveSanitizers(),
                canSave: $config->configurator !== null,
            );
        }

        $sanitizers = new SanitizerExecutor($config->sanitizer, $config->fieldSanitizers);

        return StagedRowEditor::fromSchema($properties, static fn (): ?SanitizerExecutor => $sanitizers->isEmpty() ? null : $sanitizers);
    }

    /**
     * The inline options a staged run's refine and commit run with when rebuilt
     * from the run ({@see fromStagedRun()}): its AI-call retries, completion
     * handlers, failure report and completion message class.
     */
    public static function stagedRunOptions(SolarisBatchRun $run): Inline
    {
        $config = self::decryptStagedConfig($run);
        $meta = $run->meta ?? [];

        $options = Inline::make()
            ->retries($config->run->aiRetries, $config->run->aiBackoff)
            ->onCompletion((array) ($meta['completionHandlers'] ?? []))
            ->failureReport((bool) ($meta['attach_failure_report'] ?? true));

        if ($config->completionMessage !== null) {
            $options->completionMessage($config->completionMessage);
        }

        return $options;
    }

    /**
     * Whether this generator can be rebuilt from the run it stages (spec 60) —
     * needed for queued staging and the review page, not for the action's
     * overlay (which rebuilds from the action). A closure (prompt over the rows,
     * handler, retryWhen, write hook, sanitizer), tools or local attachments need
     * a configurator ({@see reviewUsing()}); a closure completion message or
     * per-row attachments on a Handle destination cannot be rebuilt at all.
     * `$options` are the run's options (their completion message counts).
     *
     * @throws InvalidArgumentException naming what cannot be stored, and how to fix it
     */
    public function ensureRebuildableFromRun(Inline|Queued|null $options = null): void
    {
        $previous = $this->runOptions;
        $this->runOptions = $options ?? $this->runOptions;

        try {
            ['restore' => $restore, 'blockers' => $blockers] = $this->rebuildGaps();
        } finally {
            $this->runOptions = $previous;
        }

        self::assertRebuildable($restore, $blockers, $this->reviewConfigurator);
    }

    /**
     * @param  array<int, string>  $restore
     * @param  array<int, string>  $blockers
     */
    protected static function assertRebuildable(array $restore, array $blockers, ?string $configurator): void
    {
        if ($blockers !== []) {
            throw new InvalidArgumentException('AiGenerator: this run cannot be rebuilt from its stored config (review page, queued staging), not even by a ->reviewUsing() configurator: it has '.implode(', ', $blockers).'.');
        }

        if ($restore !== [] && $configurator === null) {
            throw new InvalidArgumentException('AiGenerator: this run cannot be rebuilt from its stored config (review page, queued staging): it has '.implode(', ', $restore).'. Restore them in a '.class_basename(StagedRunConfigurator::class).' registered with ->reviewUsing(YourConfigurator::class).');
        }
    }

    /**
     * What the stored config leaves out: `restore` — parts a configurator must
     * put back — and `blockers` — parts nothing can put back.
     *
     * @return array{restore: array<int, string>, blockers: array<int, string>}
     */
    protected function rebuildGaps(): array
    {
        $restore = [];
        $blockers = [];

        if ($this->prompt instanceof Closure && $this->sourceRows() !== null) {
            $restore[] = 'a closure prompt over the rows';
        }

        if (! SanitizerExecutor::make($this->sanitizer, $this->fieldSanitizers)->isSerializable()) {
            $restore[] = 'a closure sanitizer';
        }

        $destination = $this->destination;

        if ($destination instanceof Handle) {
            if ($destination->getHandler() instanceof Closure) {
                $restore[] = 'a closure handler';
            }

            if ($destination->getRetryWhen() instanceof Closure) {
                $restore[] = 'a closure retryWhen';
            }

            if ($this->inputRows instanceof PerRowSource && $this->inputRows->getAttachmentsResolver() !== null) {
                $blockers[] = 'per-row attachments on a Handle destination';
            }
        } elseif ($destination !== null) {
            if ($destination->getAfterWritten() instanceof Closure) {
                $restore[] = 'a closure afterWritten hook';
            }

            if ($destination->getAfterChunkWritten() instanceof Closure) {
                $restore[] = 'a closure afterChunkWritten hook';
            }
        }

        if ($this->tools !== null) {
            $restore[] = 'tools';
        }

        if ($this->fieldMetadata instanceof ClosureFieldMetadata) {
            $restore[] = 'a closure fieldMetadata';
        }

        if ($this->storableAttachments() === null) {
            $restore[] = 'local attachments';
        }

        if ($this->runOptions?->getCompletionMessage() instanceof Closure) {
            $blockers[] = 'a closure completionMessage (use a class implementing '.CompletionMessage::class.')';
        }

        return ['restore' => $restore, 'blockers' => $blockers];
    }

    /**
     * The run's `review` meta: the configurator class, the parts it must
     * restore, the parts nothing can, and the encrypted {@see StagedRunConfig}.
     *
     * The tenant ({@see StagedRunTenant}) is a plain copy for queries; the
     * encrypted config holds the trusted one.
     *
     * @return array{configurator: class-string<StagedRunConfigurator>|null, restore: array<int, string>, blockers: array<int, string>, config: string|null, tenant: array{type: string, key: string}|null}
     */
    protected function reviewMeta(SolarisBatchRun $run): array
    {
        ['restore' => $restore, 'blockers' => $blockers] = $this->rebuildGaps();

        try {
            $config = Crypt::encrypt($this->stagedRunConfig($run));
        } catch (Throwable $e) {
            // A sanitizer or schema object that does not serialise, or no app key:
            // the run still stages (the overlay rebuilds from the action), it just
            // cannot be rebuilt from the run. The message stays out of the meta.
            report($e);
            $config = null;
            $blockers[] = 'a config that cannot be stored ('.$e::class.')';
        }

        return [
            'configurator' => $this->reviewConfigurator,
            'restore' => $restore,
            'blockers' => $blockers,
            'config' => $config,
            'tenant' => StagedRunTenant::current(),
        ];
    }

    /**
     * This generator's closure-free snapshot for {@see fromStagedRun()}.
     */
    protected function stagedRunConfig(SolarisBatchRun $run): StagedRunConfig
    {
        $default = $this->sanitizer === null ? null : SanitizerExecutor::wrap($this->sanitizer);
        $default = $default !== null && (new SanitizerExecutor($default))->isSerializable() ? $default : null;

        $fields = [];
        foreach ($this->fieldSanitizers as $field => $sanitizer) {
            $wrapped = SanitizerExecutor::wrap($sanitizer);

            if ((new SanitizerExecutor(null, [$field => $wrapped]))->isSerializable()) {
                $fields[$field] = $wrapped;
            }
        }

        $sanitizers = new SanitizerExecutor($default, $fields);
        $gaps = $this->rebuildGaps();
        $requirements = $this->restoreRequirements();
        $completionMessage = $this->runOptions?->getCompletionMessage();
        $destination = $this->destination;

        return new StagedRunConfig(
            run: $this->makeRunConfig($run, 1, $sanitizers->isEmpty() ? null : $sanitizers),
            prompt: $this->storablePrompt(),
            rowsMode: match (true) {
                $this->inputRows instanceof ExtractedRows => StagedRunConfig::ROWS_EXTRACT,
                $this->sourceRows() === null => StagedRunConfig::ROWS_SCRATCH,
                $this->inputRows instanceof PerRowSource => StagedRunConfig::ROWS_PER_ROW,
                default => StagedRunConfig::ROWS_BATCHED,
            },
            perCall: $this->inputRows instanceof SourceRows ? $this->inputRows->getPerCall() : 1,
            contextColumns: $this->contextColumns(),
            recordCount: $this->recordCount(),
            destinationStored: $destination instanceof Handle
                ? ! $destination->getHandler() instanceof Closure && ! $destination->getRetryWhen() instanceof Closure
                : $destination !== null && ! $destination->getAfterWritten() instanceof Closure && ! $destination->getAfterChunkWritten() instanceof Closure,
            attachments: $this->storableAttachments() ?? [],
            sanitizer: $default,
            fieldSanitizers: $fields,
            completionMessage: is_string($completionMessage) ? $completionMessage : null,
            configurator: $this->reviewConfigurator,
            restore: $gaps['restore'],
            blockers: $gaps['blockers'],
            runId: $run->id,
            restoreParts: $requirements['parts'],
            restoreSanitizers: $requirements['sanitizers'],
            tenant: StagedRunTenant::current(),
            fieldMetadataInstructions: $this->getFieldMetadataInstructions(),
        );
    }

    /**
     * The prompt as text: a string as is, a View rendered, a from-scratch
     * closure called with the user input (as staging does). A closure over the
     * rows has no single text: null, for the configurator to restore.
     */
    protected function storablePrompt(): ?string
    {
        $prompt = $this->instruction();

        if ($prompt instanceof Closure) {
            if ($this->sourceRows() !== null) {
                return null;
            }

            $prompt = $prompt($this->resolveUserInput());
        }

        return (string) ($prompt instanceof View ? $prompt->render() : $prompt);
    }

    /**
     * The run-level attachments as File::toArray() payloads, or null when one
     * cannot be stored (a local path, a non-Arrayable file).
     *
     * @return array<int, array<string, mixed>>|null
     */
    protected function storableAttachments(): ?array
    {
        try {
            return $this->serializeAttachments($this->attachments);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function applyStagedConfig(StagedRunConfig $config, array $userInput): void
    {
        $batch = $config->run;

        $this->prompt($config->prompt ?? '')
            ->provider($batch->provider, $batch->model)
            ->timeout($batch->timeout)
            ->options($batch->generationOptions())
            ->eventSource($batch->actionName, $batch->actionClass)
            ->attachments(self::configFiles($config))
            ->runData($batch->runData);

        if ($batch->modelClass !== null) {
            $this->forModel($batch->modelClass)
                ->only($batch->onlyColumns)
                ->except($batch->exceptColumns)
                ->columnHints($batch->columnHints)
                ->columnEnums($batch->columnEnums);
        }

        if ($batch->customSchema !== null) {
            $properties = $batch->customSchema;
            $this->schema(static fn (): array => $properties);
        }

        if ($config->sanitizer !== null) {
            $this->sanitize($config->sanitizer);
        }

        foreach ($config->fieldSanitizers as $field => $sanitizer) {
            $this->sanitizeField($field, $sanitizer);
        }

        if ($batch->fieldMetadata !== null) {
            $this->fieldMetadata($batch->fieldMetadata);
        }

        $this->fieldMetadataInstructions($config->fieldMetadataInstructions);

        $rows = match ($config->rowsMode) {
            StagedRunConfig::ROWS_SCRATCH => Rows::generate($config->recordCount),
            StagedRunConfig::ROWS_EXTRACT => Rows::extract(),
            StagedRunConfig::ROWS_PER_ROW => Rows::from([])->context($config->contextColumns)->onePerCall(),
            default => Rows::from([])->perCall($config->perCall)->context($config->contextColumns),
        };
        $this->inputRows($rows->userInput($userInput));

        if ($config->destinationStored) {
            $this->resultsTo($this->storedDestination($batch));
        }
    }

    protected function storedDestination(BatchRunConfig $batch): Create|Update|Handle
    {
        if ($batch->writeTerminal === null) {
            $handler = $batch->handler ?? throw new UnexpectedValueException('AiGenerator: a stored Handle destination has no handler class.');

            $handle = ($batch->handlerPerChunk ? Handle::bulk($handler) : Handle::using($handler))
                ->tries($batch->handlerTries)
                ->backoff($batch->handlerBackoff)
                ->collectResults($batch->collectResults);

            return $batch->handlerRetryWhen === null ? $handle : $handle->retryWhen($batch->handlerRetryWhen);
        }

        $destination = ($batch->writeTerminal === RecordWriter::UPDATE ? Update::records() : Create::records())
            ->collectResults($batch->collectResults);

        if ($batch->afterWritten !== null) {
            $destination->afterWritten($batch->afterWritten);
        }

        if ($batch->afterChunkWritten !== null) {
            $destination->afterChunkWritten($batch->afterChunkWritten);
        }

        return $destination;
    }

    /**
     * The run data that goes with a run. A staged run always has its own: from
     * its encrypted config, or from its meta when that cannot be read. Never this
     * generator's: worked out again at the approve, it could link the rows to
     * another parent. This generator's own applies to any other run.
     *
     * @return array<string, mixed>
     */
    protected function runDataOf(?SolarisBatchRun $run): array
    {
        if (! isset($run->meta['staging'])) {
            return $this->runData;
        }

        return self::storedConfigOf($run)->runData ?? $run->meta['runData'] ?? [];
    }

    /** @return array<string, mixed> */
    protected function fixedAttributes(): array
    {
        return $this->storedFixedAttributes
            ?? ($this->destination instanceof Create ? $this->destination->getFixedAttributes() : []);
    }

    /**
     * The fixed attributes that go with a run. A staged run always has its own,
     * as its run data ({@see runDataOf()}); they are only in its encrypted config,
     * so without that the rows would be written without them.
     *
     * @return array<string, mixed>
     *
     * @throws StagedRunException when the run has them but its config cannot be read
     */
    protected function fixedAttributesOf(?SolarisBatchRun $run): array
    {
        if (! isset($run->meta['staging'])) {
            return $this->fixedAttributes();
        }

        $config = self::storedConfigOf($run);

        if ($config === null && ($run->meta['staging']['fixed_attributes'] ?? false)) {
            throw StagedRunException::unreadableConfig();
        }

        return $config->fixedAttributes ?? [];
    }

    /**
     * Run `$callback` with the run's fixed attributes in place of this
     * generator's own, which come back afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws StagedRunException when the run has them but its config cannot be read
     */
    protected function withFixedAttributesOf(SolarisBatchRun $run, Closure $callback): mixed
    {
        $previous = $this->storedFixedAttributes;

        try {
            $this->storedFixedAttributes = $this->fixedAttributesOf($run);

            return $callback();
        } finally {
            $this->storedFixedAttributes = $previous;
        }
    }

    /**
     * The columns left out of the response schema: {@see except()}'s and the
     * fixed attributes'. The stored configs carry the same list.
     *
     * @return array<int, string>
     */
    protected function excludedColumns(): array
    {
        $fixed = array_diff(array_keys($this->fixedAttributes()), $this->exceptColumns);

        return [...$this->exceptColumns, ...array_values($fixed)];
    }

    /**
     * What the run was staged with, from its encrypted config. Null when the
     * config cannot be read.
     */
    protected static function storedConfigOf(SolarisBatchRun $run): ?BatchRunConfig
    {
        try {
            return self::decryptStagedConfig($run)->run;
        } catch (InvalidArgumentException|UnexpectedValueException) {
            return null;
        }
    }

    protected static function decryptStagedConfig(SolarisBatchRun $run): StagedRunConfig
    {
        $stored = $run->meta['review']['config'] ?? null;

        if (! is_string($stored)) {
            throw new InvalidArgumentException("AiGenerator: run {$run->id} has no stored generator config; only a run staged with ->stageInline() or ->stageQueued() can be rebuilt.");
        }

        // The access policy and the tenant check read it several times per request: decrypt once per run instance and ciphertext.
        self::$decryptedConfigs ??= new WeakMap;
        $cached = self::$decryptedConfigs[$run] ?? null;

        if ($cached !== null && $cached[0] === $stored) {
            return $cached[1];
        }

        $config = self::decryptConfig($stored, $run->id);
        self::$decryptedConfigs[$run] = [$stored, $config];

        return $config;
    }

    /**
     * An encrypted {@see StagedRunConfig}, refused unless it was stored for `$runId`.
     */
    protected static function decryptConfig(string $stored, string $runId): StagedRunConfig
    {
        try {
            $config = Crypt::decrypt($stored);
        } catch (DecryptException $e) {
            throw new InvalidArgumentException("AiGenerator: the stored generator config of run {$runId} cannot be read (was the app key rotated?).", 0, $e);
        }

        if (! $config instanceof StagedRunConfig) {
            throw new UnexpectedValueException("AiGenerator: the stored generator config of run {$runId} is not a StagedRunConfig.");
        }

        if ($config->runId !== $runId) {
            throw new InvalidArgumentException("AiGenerator: the stored generator config of run {$runId} was stored on another run; refusing it.");
        }

        return $config;
    }

    /**
     * @template T
     *
     * @param  T|Closure  $value
     * @return T|null
     */
    protected static function withoutClosure(mixed $value): mixed
    {
        return $value instanceof Closure ? null : $value;
    }

    /**
     * Dispatch the run to the queue (a Bus::batch of per-chunk jobs) and return the
     * persisted {@see SolarisBatchRun} handle — the outcome arrives later via events
     * + completion handlers. Always tracks (the run row aggregates per-chunk
     * outcomes). Records-loop vs from-scratch is inferred from the input rows.
     *
     * With a {@see reviewUsing()} configurator (spec 60) every worker rebuilds
     * this generator from its stored config and applies the configurator's
     * `configure()`, so the tools and the closures it restores (handler,
     * retryWhen, sanitizer, write hooks) are used on the worker; those closures
     * are then accepted here. Without one, tools are not sent on the worker and
     * a closure is rejected. A closure completion message is always rejected.
     */
    public function runQueued(?Queued $options = null): SolarisBatchRun
    {
        $this->validateRun(queued: true, options: $options);
        $this->startPreset();

        $this->runOptions = $options;

        if ($this->reviewConfigurator === null) {
            $this->ensureNoQueuedClosures();
        } else {
            $this->ensureNoClosureCompletionMessage();
            // The workers rebuild this generator from its stored config: it must store.
            $this->ensureStorableStagedConfig();
        }

        $rows = $this->sourceRows();

        if ($rows === null) {
            return $this->dispatchQueuedFromScratch();
        }

        return $this->inputRows instanceof PerRowSource
            ? $this->dispatchQueuedEach($this->inputRows, $rows)
            : $this->dispatchQueuedRecordsLoop($rows);
    }

    /**
     * runQueued() without a configurator: a closure cannot reach the worker.
     *
     * @throws RuntimeException
     */
    protected function ensureNoQueuedClosures(): void
    {
        if ($this->resolveSanitizers()?->isSerializable() === false) {
            throw new RuntimeException('AiGenerator ->runQueued() cannot serialise a closure sanitizer to the worker — use a Sanitizer class (e.g. StripTagsSanitizer) instead of a closure, or run inline.');
        }

        if ($this->writeDestination()?->getAfterWritten() instanceof Closure) {
            throw new RuntimeException('AiGenerator ->runQueued() cannot serialise a closure afterWritten hook to the worker — use a class implementing AfterWritten, or run inline.');
        }

        if ($this->writeDestination()?->getAfterChunkWritten() instanceof Closure) {
            throw new RuntimeException('AiGenerator ->runQueued() cannot serialise a closure afterChunkWritten hook to the worker — use a class implementing AfterChunkWritten, or run inline.');
        }

        if ($this->destination instanceof Handle && $this->destination->getHandler() instanceof Closure) {
            throw new RuntimeException('AiGenerator ->runQueued() cannot serialise a closure handler to the worker — use a class implementing RowHandler (or ChunkHandler for Handle::bulk()), or run inline.');
        }

        if ($this->destination instanceof Handle && $this->destination->getRetryWhen() instanceof Closure) {
            throw new RuntimeException('AiGenerator ->runQueued() cannot serialise a closure retryWhen to the worker — use a class implementing RetryDecider, or run inline.');
        }

        if ($this->fieldMetadata instanceof ClosureFieldMetadata) {
            throw new RuntimeException('AiGenerator ->runQueued() cannot serialise a closure fieldMetadata to the worker — use a FieldMetadata class (e.g. EvidenceMetadata::make()), or run inline.');
        }

        $this->ensureNoClosureCompletionMessage();
    }

    /**
     * A queued run's completion message runs in FinalizeRun from the run's meta,
     * so only a class can reach it — with or without a configurator.
     *
     * @throws RuntimeException
     */
    protected function ensureNoClosureCompletionMessage(): void
    {
        if ($this->runOptions?->getCompletionMessage() instanceof Closure) {
            throw new RuntimeException('AiGenerator ->runQueued() cannot serialise a closure completionMessage to the worker — use a class implementing CompletionMessage, or run inline.');
        }
    }

    /**
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     */
    protected function dispatchQueuedRecordsLoop(iterable $rows): SolarisBatchRun
    {
        // Before the run exists: a file the worker can't reach leaves no run behind.
        $attachments = $this->serializeAttachments($this->attachments);

        $run = $this->createTrackedRun(is_countable($rows) ? count($rows) : null);
        // chunkRows() materialises the rows anyway; the array gives the job count the throttle window needs.
        $chunks = [...BatchProcessor::chunkRows($rows, $this->perCall())];
        $config = $this->buildRunConfig($run, count($chunks));
        $promptBuilder = new BatchPromptBuilder($this->resolveIdentifierKey(), $this->contextColumns());
        $userInput = $this->resolveUserInput();

        (new QueuedRunner)->dispatch(
            run: $run,
            config: $config,
            chunks: $chunks,
            renderPrompt: fn (array $chunk): string => $this->withMetadataPrompt($promptBuilder->build($this->instruction(), $chunk, $userInput)),
            buildDescriptors: fn (array $chunk): array => $this->buildChunkDescriptors($chunk),
            attachments: $attachments,
            precheck: $this->contextGuard(),
        );

        return $run;
    }

    /**
     * One job per row (spec 53). Run-level files are serialised and every row's
     * prompt and descriptor rendered first, so a problem there (a bad run-level
     * file, a throwing prompt closure/View) aborts before any run row exists.
     * Each row's own files are then resolved and serialised at dispatch (they
     * need the run's sink), and a problem there fails only that row.
     *
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     */
    protected function dispatchQueuedEach(PerRowSource $source, iterable $rows): SolarisBatchRun
    {
        $attachments = $this->serializeAttachments($this->attachments);
        $promptBuilder = new BatchPromptBuilder($this->resolveIdentifierKey(), $this->contextColumns());
        $userInput = $this->resolveUserInput();

        $prepared = [];
        foreach ($rows as $row) {
            // The context-column guard (spec 62): such a row gets no prompt and no job.
            $skip = $promptBuilder->missingContextReason($row);
            $prompt = $skip === null ? $this->withMetadataPrompt($promptBuilder->buildSingle($this->instruction(), $row, $userInput)) : '';
            $prepared[] = [$row, $prompt, $this->buildChunkDescriptors([$row])[0], $skip];
        }

        $run = $this->createTrackedRun(count($prepared));
        $resolver = $source->getAttachmentsResolver();

        (new QueuedRunner)->dispatchEach(
            run: $run,
            config: $this->buildRunConfig($run, count($prepared)),
            rows: $prepared,
            serializeRowFiles: fn (array|Model $row): array => $resolver === null
                ? []
                : $this->serializeAttachments($this->normalizeRowFiles($resolver($row))),
            attachments: $attachments,
        );

        return $run;
    }

    protected function dispatchQueuedFromScratch(): SolarisBatchRun
    {
        $instruction = $this->promptWithoutSourceRows($this->resolveUserInput());
        // Before the run exists: a file the worker can't reach leaves no run behind.
        $attachments = $this->serializeAttachments($this->attachments);

        $run = $this->createTrackedRun(null);   // total unknown until the model answers
        $config = $this->buildRunConfig($run);

        (new QueuedRunner)->dispatchSingleCall($run, $config, $instruction, $attachments);

        return $run;
    }

    /**
     * @param  int  $jobCount  the number of jobs the run dispatches (sizes the throttle window)
     */
    protected function buildRunConfig(SolarisBatchRun $run, int $jobCount = 1): BatchRunConfig
    {
        if ($this->reviewConfigurator !== null) {
            // The worker rebuilds this generator (configurator applied) and takes its sanitizers from it.
            return $this->makeRunConfig($run, $jobCount, null, rebuildConfig: Crypt::encrypt($this->stagedRunConfig($run)));
        }

        // runQueued() has already rejected closure hooks, so these are class-strings or null.
        $afterWritten = $this->writeDestination()?->getAfterWritten();
        $afterChunkWritten = $this->writeDestination()?->getAfterChunkWritten();

        if ($afterWritten instanceof Closure || $afterChunkWritten instanceof Closure) {
            throw new LogicException('AiGenerator::buildRunConfig() received a closure write hook; runQueued() should have rejected it.');
        }

        // runQueued() has already rejected a closure handler too.
        $handle = $this->destination instanceof Handle ? $this->destination : null;
        $handler = $handle?->getHandler();

        $retryWhen = $handle?->getRetryWhen();

        if ($handler instanceof Closure || $retryWhen instanceof Closure) {
            throw new LogicException('AiGenerator::buildRunConfig() received a closure handler or retryWhen; runQueued() should have rejected it.');
        }

        return $this->makeRunConfig($run, $jobCount, $this->resolveSanitizers());
    }

    /**
     * The worker config of this generator, closures left out: a closure write
     * hook, handler or retryWhen becomes null. {@see buildRunConfig()} has
     * rejected them for a queued run; a staged run's snapshot
     * ({@see StagedRunConfig()}) lists them for its configurator instead.
     */
    protected function makeRunConfig(SolarisBatchRun $run, int $jobCount, ?SanitizerExecutor $sanitizers, bool $staging = false, ?string $rebuildConfig = null): BatchRunConfig
    {
        $afterWritten = self::withoutClosure($this->writeDestination()?->getAfterWritten());
        $afterChunkWritten = self::withoutClosure($this->writeDestination()?->getAfterChunkWritten());
        $handle = $this->destination instanceof Handle ? $this->destination : null;
        $handler = self::withoutClosure($handle?->getHandler());
        $retryWhen = self::withoutClosure($handle?->getRetryWhen());

        $queued = $this->runOptions instanceof Queued ? $this->runOptions : null;
        $throttle = $queued?->getThrottle();

        return new BatchRunConfig(
            actionName: $this->sourceName,
            modelClass: $this->modelClass,
            onlyColumns: $this->onlyColumns,
            exceptColumns: $this->excludedColumns(),
            columnHints: $this->columnHints,
            columnEnums: $this->columnEnums,
            identifierKey: $this->resolveIdentifierKey(),
            writeTerminal: $this->writeTerminal(),
            provider: $this->resolveProvider(),
            model: $this->resolveModel(),
            timeout: $this->resolveTimeout(),
            runId: $run->id,
            temperature: $this->callOptions()->temperature,
            maxTokens: $this->callOptions()->maxTokens,
            maxSteps: $this->callOptions()->maxSteps,
            topP: $this->callOptions()->topP,
            sanitizers: $sanitizers,
            afterWritten: $afterWritten,
            afterChunkWritten: $afterChunkWritten,
            handler: $handler,
            handlerPerChunk: $handle?->isPerChunk() ?? false,
            customSchema: $this->resolveCustomSchemaProperties(),
            // Only a Handle run, or a worker that rebuilds the generator (configurator), reads
            // userInput on the worker; write-back payloads without a configurator stay as before.
            userInput: $handle !== null || $rebuildConfig !== null ? $this->storableUserInput() : [],
            onePerCall: $this->inputRows instanceof PerRowSource,
            queue: $queued?->getQueue() ?? FilamentSolaris::config()->getQueueName(),
            connection: $queued?->getConnection() ?? FilamentSolaris::config()->getQueueConnection(),
            throttlePerMinute: $throttle['perMinute'] ?? null,
            throttleKey: $throttle['key'] ?? 'solaris',
            throttleWindowMinutes: $throttle === null ? null : $this->throttleWindowMinutes($jobCount, $throttle['perMinute']),
            actionClass: $this->sourceClass,
            aiRetries: $this->runOptions?->getRetries() ?? 0,
            aiBackoff: $this->runOptions?->getBackoff() ?? [5, 30, 120],
            handlerTries: $handle?->getTries() ?? 1,
            handlerBackoff: $handle?->getBackoff() ?? [5, 30, 120],
            handlerRetryWhen: $retryWhen,
            collectResults: $this->collectsResults(),
            staging: $staging,
            rebuildConfig: $rebuildConfig,
            fieldMetadata: $this->fieldMetadata instanceof ClosureFieldMetadata ? null : $this->fieldMetadata,
            extract: $this->inputRows instanceof ExtractedRows,
            runData: $this->runData,
            fixedAttributes: $this->fixedAttributes(),
            strictSchema: $this->callOptions()->strictSchema === true,
            providerOptions: $this->callOptions()->providerOptions,
        );
    }

    /**
     * The configured window, stretched so a large throttled run can drain within
     * it: its jobs need ceil(jobs / perMinute) minutes, plus an hour of slack.
     */
    protected function throttleWindowMinutes(int $jobCount, int $perMinute): int
    {
        return max(FilamentSolaris::config()->getThrottleWindowMinutes(), (int) ceil($jobCount / $perMinute) + 60);
    }

    /**
     * The custom ->schema() property map, resolved once for the worker (the
     * closure cannot serialise; the resolved Type map can). Only a Handle run
     * without forModel() has one; null otherwise.
     *
     * @return array<string, Type>|null
     */
    protected function resolveCustomSchemaProperties(): ?array
    {
        if (! $this->destination instanceof Handle || $this->modelClass !== null || $this->schemaResolver === null) {
            return null;
        }

        return ($this->schemaResolver)(new JsonSchemaTypeFactory);
    }

    /**
     * Serialize resolved attachments for the queue. File::toArray() ⇄ fromArray() is
     * symmetric, so disk-backed / base64 / remote files travel fine. A `local-*`
     * file is a transient local path a worker can't read — reject it at dispatch.
     *
     * @param  array<int, File>  $files
     * @return array<int, array<string, mixed>>
     */
    protected function serializeAttachments(array $files): array
    {
        return array_map(static function (File $file): array {
            if (! $file instanceof Arrayable) {
                throw new RuntimeException('AiGenerator ->runQueued() attachments must be serializable (Arrayable). Got: '.$file::class);
            }

            /** @var array<string, mixed> $data */
            $data = $file->toArray();

            if (str_starts_with((string) ($data['type'] ?? ''), 'local-')) {
                throw new RuntimeException('AiGenerator ->runQueued() attachments must be disk-backed (Storage) or base64; a local filesystem path is not reachable from a worker. Got: '.$data['type']);
            }

            return $data;
        }, $files);
    }

    /**
     * Minimal per-row descriptor the worker needs to match + write back:
     * Update::records() carries just the pk; Create::records() and Handle carry
     * the row snapshot (a Handle's RowResult::$source on the worker).
     *
     * @param  array<int, array<string, mixed>|Model>  $chunk
     * @return array<int, array<string, mixed>>
     */
    protected function buildChunkDescriptors(array $chunk): array
    {
        $identifierKey = $this->resolveIdentifierKey();

        if ($identifierKey !== '_index') {
            return array_map(static fn ($row): array => [$identifierKey => $row->getKey()], $chunk);
        }

        return array_map(static fn ($row): array => $row instanceof Model ? $row->toArray() : $row, array_values($chunk));
    }

    protected function runBatch(): BatchSummary
    {
        $rows = $this->sourceRows();

        if ($rows === null) {
            return $this->runFromScratch();
        }

        if ($this->inputRows instanceof PerRowSource) {
            return $this->runEach($this->inputRows, $rows);
        }

        $run = $this->isTracked()
            ? $this->createTrackedRun(is_countable($rows) ? count($rows) : null)
            : null;

        return (new InlineRunner)->run(
            actionName: $this->sourceName,
            rows: $rows,
            batchSize: $this->perCall(),
            identifierKey: $this->resolveIdentifierKey(),
            generateResponse: $this->withAiRetries($this->buildBatchResponseGenerator()),
            terminal: $this->buildTerminal($run),
            run: $run,
            completionHandlers: $this->completionHandlers(),
            userInput: $this->resolveUserInput(),
            completionMessage: $this->runOptions?->getCompletionMessage(),
            envelopes: $this->fieldEnvelopes(),
            precheck: $this->contextGuard(),
            runData: $this->runData,
        );
    }

    /**
     * One call per row: each row's files are resolved just before its call, the
     * call carries the single-record prompt and the envelope-free schema, and its
     * object is written through the destination's terminal as a one-row chunk.
     *
     * @param  iterable<int, array<string, mixed>|Model>  $rows
     */
    protected function runEach(PerRowSource $source, iterable $rows): BatchSummary
    {
        $run = $this->isTracked()
            ? $this->createTrackedRun(is_countable($rows) ? count($rows) : null)
            : null;

        $resolver = $source->getAttachmentsResolver();
        $promptBuilder = new BatchPromptBuilder($this->resolveIdentifierKey(), $this->contextColumns());
        $userInput = $this->resolveUserInput();

        return (new InlineRunner)->runEach(
            actionName: $this->sourceName,
            rows: $rows,
            identifierKey: $this->resolveIdentifierKey(),
            renderPrompt: fn (array|Model $row): string => $this->withMetadataPrompt($promptBuilder->buildSingle($this->instruction(), $row, $userInput)),
            resolveAttachments: fn (array|Model $row): array => $resolver === null ? [] : $this->normalizeRowFiles($resolver($row)),
            callOne: $this->withAiRetries($this->buildRowCaller()),
            terminal: $this->buildTerminal($run),
            run: $run,
            completionHandlers: $this->completionHandlers(),
            userInput: $this->resolveUserInput(),
            completionMessage: $this->runOptions?->getCompletionMessage(),
            envelopes: $this->fieldEnvelopes(),
            precheck: $this->contextGuard(),
            runData: $this->runData,
        );
    }

    /**
     * A per-row attachments closure returns a File or a list of Files (an
     * UploadedFile is converted); a single one is wrapped. Anything else throws
     * (the row fails with `attachments error:`).
     *
     * @return array<int, File>
     */
    protected function normalizeRowFiles(mixed $files): array
    {
        if ($files instanceof File || $files instanceof UploadedFile) {
            $files = [$files];
        }

        if (! is_array($files)) {
            throw new UnexpectedValueException('the row attachments closure must return a File or an array of File, got '.get_debug_type($files).'.');
        }

        foreach ($files as $key => $file) {
            if ($file instanceof UploadedFile) {
                $files[$key] = UploadedAttachment::make($file);
            } elseif (! $file instanceof File) {
                throw new UnexpectedValueException('the row attachments closure must return only File objects, got '.get_debug_type($file)." at key {$key}.");
            }
        }

        return array_values($files);
    }

    /**
     * The per-row AI call: the row's prompt (rendered beforehand, outside the
     * failure guard — see {@see BatchProcessor::processEach()}), envelope-free
     * schema, run-level files then the row's own (an AiException propagates
     * and fails the row).
     *
     * @return Closure(array<string, mixed>|Model, array<int, File>, ?string): array<string, mixed>
     */
    protected function buildRowCaller(): Closure
    {
        $schemaResolver = $this->resolvePerRowSchemaResolver();

        return function (array|Model $row, array $rowFiles, ?string $instruction) use ($schemaResolver): array {
            $instruction = (string) $instruction;
            $files = [...array_values($this->attachments), ...$rowFiles];

            $agent = $this->makeAgent($instruction, $schemaResolver);

            return $this->callAgent($agent, $instruction, $files, [$row])->toArray();
        };
    }

    /**
     * Seed-from-scratch create: one structured call returning records[]/failed[],
     * write every returned record (with the destination's hooks), capture per-row
     * write errors, and finalize to a BatchSummary.
     */
    protected function runFromScratch(): BatchSummary
    {
        // total is unknown until the model answers (no input rows to count).
        $run = $this->isTracked() ? $this->createTrackedRun(null) : null;

        return (new InlineRunner)->runFromScratch(
            actionName: $this->sourceName,
            identifierKey: $this->resolveIdentifierKey(),
            generateResponse: $this->withAiRetries($this->buildFromScratchResponseGenerator()),
            terminal: $this->buildTerminal($run),
            run: $run,
            completionHandlers: $this->completionHandlers(),
            userInput: $this->resolveUserInput(),
            completionMessage: $this->runOptions?->getCompletionMessage(),
            envelopes: $this->fieldEnvelopes(),
            runData: $this->runData,
        );
    }

    /**
     * Wrap an AI-call step in the run's AI-call
     * retries (spec 55): a retryable failure calls the step again with the same
     * arguments after the backoff; the last failure propagates as before.
     */
    protected function withAiRetries(Closure $step): Closure
    {
        $options = $this->runOptions;

        if ($options === null || $options->getRetries() === 0) {
            return $step;
        }

        $policy = RetryPolicy::forAiCalls(
            $options->getRetries(),
            $options->getBackoff(),
            FilamentSolaris::config()->getRetryMaxWaitSeconds(),
        );

        return fn (mixed ...$arguments): mixed => $policy->run(fn (): mixed => $step(...$arguments));
    }

    /**
     * The row terminal for this run: a {@see HandlerTerminal} for a Handle
     * destination, else the write-back {@see RecordWriter}. Built after the
     * tracked run exists, so a handler's RowResult key and runId — and a
     * collected result's key — use its id; an untracked run keys rows on one
     * UUID per run.
     */
    protected function buildTerminal(?SolarisBatchRun $run, bool $sanitize = true): RowTerminal
    {
        $runData = $this->runDataOf($run);
        $keyPrefix = $run->id ?? (string) Str::uuid();
        $sanitizers = $sanitize ? $this->resolveSanitizers() : null;

        if ($this->destination instanceof Handle) {
            return new HandlerTerminal(
                $this->destination,
                $keyPrefix,
                $run?->id,
                $this->resolveUserInput(),
                $sanitizers,
                $runData,
            );
        }

        return $this->buildRecordWriter($keyPrefix, $sanitizers)
            ->withRunValues($runData, $this->fixedAttributesOf($run));
    }

    /**
     * The write-back terminal for this run, carrying the destination's hooks
     * and result collection (read at run time, like the other destination values).
     *
     * @param  string  $resultKeyPrefix  prefix of a collected result's key: the run id, or a per-run UUID
     */
    protected function buildRecordWriter(string $resultKeyPrefix = '', ?SanitizerExecutor $sanitizers = null): RecordWriter
    {
        return new RecordWriter(
            $this->modelClass,
            $this->writeTerminal(),
            $sanitizers,
            $this->writeDestination()?->getAfterWritten(),
            $this->writeDestination()?->getAfterChunkWritten(),
            $this->writeDestination()?->collectsResults() ?? false,
            $resultKeyPrefix,
        );
    }

    /**
     * Real from-scratch step: assemble the seed prompt, call the agent once, fire
     * events. Re-wraps an AiException as BatchGenerationException for symmetry with
     * the records-loop path.
     *
     * @return Closure(array<int, array<string, mixed>|Model>): BatchResponse
     */
    protected function buildFromScratchResponseGenerator(): Closure
    {
        $schemaResolver = $this->resolveBatchSchemaResolver();
        $userInput = $this->resolveUserInput();

        return function (array $batch) use ($schemaResolver, $userInput): BatchResponse {
            $instruction = $this->promptWithoutSourceRows($userInput);

            $agent = $this->makeAgent($instruction, $schemaResolver);

            try {
                $response = $this->callAgent($agent, $instruction);
            } catch (AiException $e) {
                throw new BatchGenerationException($e->getMessage(), (int) $e->getCode(), $e);
            }

            return BatchResponse::fromUnsourcedCall($response);
        };
    }

    /**
     * Real per-batch step: assemble the prompt, call the agent, fire events, and
     * normalise failures to BatchGenerationException so the processor marks the
     * whole batch failed (rather than aborting the run).
     *
     * @return Closure(array<int, array<string, mixed>|Model>): BatchResponse
     */
    protected function buildBatchResponseGenerator(): Closure
    {
        $promptBuilder = new BatchPromptBuilder($this->resolveIdentifierKey(), $this->contextColumns());
        $schemaResolver = $this->resolveBatchSchemaResolver();
        $userInput = $this->resolveUserInput();

        return function (array $batch) use ($promptBuilder, $schemaResolver, $userInput): BatchResponse {
            [$instruction, $rows] = $promptBuilder->buildWithRows($this->instruction(), $batch, $userInput);
            $instruction = $this->withMetadataPrompt($instruction);

            $agent = $this->makeAgent($instruction, $schemaResolver);

            try {
                $response = $this->callAgent($agent, $instruction, null, $rows);
            } catch (AiException $e) {
                throw new BatchGenerationException($e->getMessage(), (int) $e->getCode(), $e);
            }

            return BatchResponse::fromArray($response->toArray());
        };
    }

    /**
     * @return Closure(JsonSchemaTypeFactory): array<string, Type>
     */
    protected function resolveBatchSchemaResolver(): Closure
    {
        $identifierKey = $this->resolveIdentifierKey();
        // forModel() or a Handle run's custom ->schema() (validateRun() guarantees one is set).
        $properties = $this->resolveSingleCallSchemaResolver();
        assert($properties !== null);
        $properties = $this->wrapFields($properties);

        return fn (JsonSchemaTypeFactory $schema): array => (new RecordsSchemaBuilder)->buildFromProperties(
            $schema,
            $properties($schema),
            $identifierKey,
            sourced: $this->sourceRows() !== null,
            extracted: $this->inputRows instanceof ExtractedRows,
        );
    }

    /**
     * `_index` (positional) for Create and Handle runs; the model's primary key for Update.
     */
    protected function resolveIdentifierKey(): string
    {
        if ($this->destination instanceof Update) {
            assert($this->modelClass !== null);

            return (new ($this->modelClass)())->getKeyName();
        }

        return '_index';
    }

    protected function createTrackedRun(?int $total): SolarisBatchRun
    {
        $userId = $this->hasUser ? $this->user?->getAuthIdentifier() : auth()->id();

        return SolarisBatchRun::start(
            actionName: $this->sourceName,
            userId: $userId === null ? null : (string) $userId,
            page: $this->livewire !== null ? $this->livewire::class : null,
            total: $total,
            userInput: $this->storableUserInput(),
            completionHandlers: $this->completionHandlers(),
            attachFailureReport: $this->attachesFailureReport(),
            collectResults: $this->collectsResults(),
            completionMessage: $this->queuedCompletionMessage(),
            runData: $this->runData,
        );
    }

    /**
     * The completion-message class a run row carries in its meta for the worker
     * (spec 56). A Closure never reaches here on a queued run (runQueued() rejects
     * it); a tracked inline run resolves its message in-process, so stores none.
     *
     * @return class-string<CompletionMessage>|null
     */
    protected function queuedCompletionMessage(): ?string
    {
        $message = $this->runOptions instanceof Queued ? $this->runOptions->getCompletionMessage() : null;

        return is_string($message) ? $message : null;
    }

    /** Whether the destination collects results (spec 56); off without a destination. */
    protected function collectsResults(): bool
    {
        return $this->destination?->collectsResults() ?? false;
    }

    /**
     * Spec 50 run validation, before any AI call. First match wins, in this order:
     * 8 conversational batch, 7 both schemas, 3 rows without destination,
     * 4 Create/Update without forModel() (spec 52: Handle without any schema),
     * 5 update without source rows,
     * 10 Inline options on a single call, 9 queued without a destination,
     * then run data on a single call and an unknown fixed attribute (spec 70).
     * Rules 1–2 (a second resultsTo()/inputRows()) throw at the setter.
     */
    protected function validateRun(bool $queued, Inline|Queued|null $options): void
    {
        $hasDestination = $this->destination !== null;

        if ($this->conversational && ($hasDestination || $this->inputRows !== null)) {
            throw new InvalidArgumentException('AiGenerator: ->conversational() is only supported on a single call, not on a batch run. Remove ->inputRows() / ->resultsTo(), or ->conversational().');
        }

        if ($this->schemaResolver !== null && $this->modelClass !== null) {
            throw new InvalidArgumentException('AiGenerator: ->forModel() and ->schema() both define the response schema; use one.');
        }

        if ($this->inputRows !== null && ! $hasDestination) {
            throw new InvalidArgumentException('AiGenerator: ->inputRows() needs ->resultsTo(); rows have nowhere to go.');
        }

        if ($this->destination instanceof Handle && $this->modelClass === null && $this->schemaResolver === null) {
            throw new InvalidArgumentException('AiGenerator: ->resultsTo(Handle::…) needs a response schema: ->forModel() or ->schema().');
        }

        if ($this->writeDestination() !== null && $this->modelClass === null) {
            throw new InvalidArgumentException('AiGenerator: ->resultsTo(Create::records() | Update::records()) requires ->forModel().');
        }

        if ($this->destination instanceof Update && ! $this->inputRows instanceof SourceRows && ! $this->inputRows instanceof PerRowSource) {
            throw new InvalidArgumentException('AiGenerator: ->resultsTo(Update::records()) needs ->inputRows(Rows::from(...)); without source rows there is nothing to update.');
        }

        if (! $queued && $options !== null && ! $hasDestination) {
            throw new InvalidArgumentException('AiGenerator: run options (Inline) only apply to a run with ->resultsTo(); this is a single call.');
        }

        if ($queued && ! $hasDestination) {
            throw new InvalidArgumentException('AiGenerator: ->runQueued() needs ->resultsTo(Create::records() | Update::records() | Handle::…); a single call cannot be queued.');
        }

        if ($this->runData !== [] && ! $hasDestination) {
            throw new InvalidArgumentException('AiGenerator: ->runData() needs ->resultsTo(); a single call hands its result back to you.');
        }

        $this->ensureFixedAttributesAreColumns();
    }

    /**
     * A key that is no column would only fail when the rows are written, after
     * the AI call is paid for.
     *
     * @throws InvalidArgumentException
     */
    protected function ensureFixedAttributesAreColumns(): void
    {
        $fixed = $this->fixedAttributes();

        if ($fixed === [] || $this->modelClass === null) {
            return;
        }

        $model = new ($this->modelClass);
        $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());

        foreach (array_keys($fixed) as $key) {
            if (! in_array((string) $key, $columns, true)) {
                throw new InvalidArgumentException("AiGenerator: ->fixedAttributes(): {$this->modelClass} has no column {$key}.");
            }
        }
    }

    /**
     * The single-call response schema: an explicit ->schema() closure, or one derived
     * from ->forModel() (+ only/except/hints/enums). Defining both is rejected
     * up front by {@see validateRun()}.
     *
     * @return (Closure(JsonSchemaTypeFactory): array<string, Type>)|null
     */
    protected function resolveSingleCallSchemaResolver(): ?Closure
    {
        if ($this->schemaResolver !== null) {
            return $this->schemaResolver;
        }

        $modelClass = $this->modelClass;

        if ($modelClass === null) {
            return null;
        }

        // Read now: the schema may be built once a refine has put this generator's own fixed attributes back.
        $excluded = $this->excludedColumns();

        return fn (JsonSchemaTypeFactory $schema): array => (new ModelSchemaResolver)->resolve(
            $schema,
            $modelClass,
            $this->onlyColumns,
            $excluded,
            $this->columnHints,
            $this->columnEnums,
        );
    }

    /**
     * Schema for one call per row: the response is the row's own output, so no
     * `records`/`failed` envelope. Identical to the single-call schema (custom
     * ->schema() as-is, or the forModel() property map), so it reuses it — each
     * field wrapped in its metadata envelope with ->fieldMetadata() on.
     *
     * @return Closure(JsonSchemaTypeFactory): array<string, Type>
     */
    protected function resolvePerRowSchemaResolver(): Closure
    {
        $resolver = $this->resolveSingleCallSchemaResolver();
        assert($resolver !== null, 'A per-row run needs ->schema() or ->forModel().');

        return $this->wrapFields($resolver);
    }

    /**
     * The one call without rows: the prompt, or `$message` as the next turn of a
     * conversation ({@see continueConversation()}).
     *
     * @param  array<int, File>  $files  with the message
     */
    protected function runSingleStructuredCall(?string $message = null, ?string $conversationId = null, array $files = []): GenerationResult
    {
        $instruction = $this->instruction();
        $prompt = (string) ($instruction instanceof View ? $instruction->render() : $instruction);

        $schemaResolver = $this->resolveSingleCallSchemaResolver();

        if ($message === null) {
            SolarisPromptLogger::logPrompt($prompt, $schemaResolver);
        }

        $agent = $this->makeAgent($prompt, $schemaResolver, $this->conversational);
        $this->joinConversation($agent, $conversationId, $this->actingUser());

        SolarisPromptLogger::logAgentSchema($agent);

        $response = $message === null
            ? $this->callAgent($agent, $prompt)
            : $this->callAgent($agent, $message, $files, refinement: true);

        $raw = $response->toArray();

        SolarisPromptLogger::logResponse($raw, $response->conversationId);

        return new GenerationResult(
            data: $this->resolveSanitizers()?->execute($raw) ?? $raw,
            usage: $response->usage,
            conversationId: $response->conversationId,
            response: $response,
        );
    }

    /** @param  (Closure(JsonSchemaTypeFactory): array<string, Type>)|null  $schema */
    private function makeAgent(string $instruction, ?Closure $schema, bool $conversational = false): SolarisAgent
    {
        $agent = SolarisAgent::withOptions($this->callOptions(), $conversational)->configure($instruction, [], $schema);

        return $this->tools === null ? $agent : $agent->withTools($this->tools);
    }

    /** The options with the config's default for strict schemas, as the provider and timeout have theirs. */
    private function callOptions(): GenerationOptions
    {
        return $this->ownOptions()->orElse(new GenerationOptions(strictSchema: FilamentSolaris::config()->getDefaultStrictSchema()));
    }

    private function ownOptions(): GenerationOptions
    {
        return $this->options->orElse($this->presetSettings()->options);
    }

    /** Continue the conversation, or start one for the user; without either the call stands alone. */
    private function joinConversation(SolarisAgent $agent, ?string $conversationId, ?Authenticatable $user): void
    {
        if (! $agent instanceof ConversationalSolarisAgent) {
            return;
        }

        if ($user !== null) {
            $agent->continueOrStart($conversationId, $user);
        } elseif ($conversationId !== null) {
            $agent->continue($conversationId);
        }
    }

    /**
     * One structured agent call with timing + Solaris event dispatch. Throws
     * {@see AiException} on failure (after firing SolarisResponseFailed); the batch
     * path re-wraps it as a BatchGenerationException.
     *
     * @param  ?array<int, File>  $attachments  the call's files; null = the run-level ->attachments()
     * @param  array<int, array<string, mixed>|Model>  $rows  the rows the call is about (see {@see AiCallDescriptor})
     * @param  bool  $refinement  a refine turn on a staged run ({@see refine()}) or a continued conversation
     */
    protected function callAgent(SolarisAgent $agent, string $prompt, ?array $attachments = null, array $rows = [], bool $refinement = false): StructuredAgentResponse
    {
        $files = $attachments ?? $this->attachments;
        $provider = $this->resolveProvider();
        $model = $this->resolveModel();
        $timeout = $this->resolveTimeout();

        return AiCaller::call(
            fn (): StructuredAgentResponse => $agent->readAnswer($agent->prompt($prompt, $files, $provider, $model, $timeout)),
            $this->sourceName,
            $this->sourceClass,
            $provider,
            $model,
            $this->actingUser(),
            $this->livewire,
            new AiCallDescriptor(
                name: $this->sourceName,
                userInput: $this->callUserInput ?? $this->resolveUserInput(),
                rows: $rows,
                sourceData: $this->callSourceData,
                prompt: $prompt,
                provider: $this->provider ?? $this->presetSettings()->provider,
                model: $this->provider === null ? $this->presetSettings()->model ?? $this->model : $this->model,
                timeout: $this->timeout ?? $this->presetSettings()->timeout,
                options: $this->ownOptions(),
                refinement: $refinement,
            ),
        );
    }

    /**
     * Headless callers get the same defaults as the actions: an unset provider
     * falls back to the configured `ai.default_provider` instead of the
     * laravel/ai default.
     *
     * @return Lab|array<int|string, string>|string|null
     */
    protected function resolveProvider(): Lab|array|string|null
    {
        return $this->provider ?? $this->presetSettings()->provider ?? FilamentSolaris::config()->getDefaultProvider();
    }

    /**
     * The configured default model only applies with the configured default
     * provider; a model for an explicitly set provider is never mixed in.
     */
    protected function resolveModel(): ?string
    {
        if ($this->provider !== null) {
            return $this->model;
        }

        $preset = $this->presetSettings();

        return $preset->provider !== null
            ? $preset->model
            : $this->model ?? FilamentSolaris::config()->getDefaultModel();
    }

    protected function resolveTimeout(): ?int
    {
        return $this->timeout ?? $this->presetSettings()->timeout ?? FilamentSolaris::config()->getDefaultTimeout();
    }
}
