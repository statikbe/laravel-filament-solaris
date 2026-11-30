<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\FormsComponent;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\UserInput;

class GenerateFormComponent extends FormsComponent
{
    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<string, mixed> */
    public array $handledData = [];

    /** @var array<int, mixed> Captured by the spec 52 handler fixtures (static: closures outlive the request). */
    public static array $handled = [];

    public function mount(): void
    {
        $this->form->fill([]);
    }

    /**
     * Supplies the record Filament injects as `$record` into action closures.
     * Built fresh per request (Livewire would strip an unsaved model held as a
     * public property).
     */
    public function getDefaultActionRecord(Action $action): ?Model
    {
        return new SeedCategory(['name' => 'Ctx']);
    }

    public function form(Schema $form): Schema
    {
        return $form->schema([
            FileUpload::make('upload'),
        ])->statePath('data');
    }

    public function buildTaxonomyAction(): AiGenerateAction
    {
        return AiGenerateAction::make('buildTaxonomy')
            ->prompt('Generate a category taxonomy.')
            ->outputSchema(fn ($s) => ['taxonomy' => $s->array()->items($s->object([
                'name' => $s->string(),
            ]))])
            ->handleUsing(fn (array $data, $livewire) => $livewire->handledData = $data);
    }

    public function missingHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('missingHandler')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['a' => $s->string()]);
    }

    public function missingSchemaAction(): AiGenerateAction
    {
        return AiGenerateAction::make('missingSchema')
            ->prompt('x')
            ->handleUsing(fn (array $data) => null);
    }

    public function throwingHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('throwingHandler')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['a' => $s->string()])
            ->handleUsing(fn (array $data) => throw new \RuntimeException('handler boom'));
    }

    public function bothSourcesAction(): AiGenerateAction
    {
        return AiGenerateAction::make('bothSources')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['a' => $s->string()])
            ->forModel(SeedCategory::class)
            ->handleUsing(fn (array $data) => null);
    }

    public function recordAwareAction(): AiGenerateAction
    {
        return AiGenerateAction::make('recordAware')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['a' => $s->string()])
            ->handleUsing(fn (array $data, $record, $livewire) => $livewire->handledData = [
                'name' => $record?->name,
                'data' => $data,
            ]);
    }

    public function seedCategoriesAction(): AiGenerateAction
    {
        return AiGenerateAction::make('seedCategories')
            ->prompt('Generate realistic blog categories.')
            ->forModel(SeedCategory::class)
            ->count(2)
            ->handleUsing(fn ($data) => collect($data->records)->each(fn (array $row) => SeedCategory::create($row)));
    }

    public function importCategoriesAction(): AiGenerateAction
    {
        return AiGenerateAction::make('importCategories')
            ->prompt('Transform this row into a SeedCategory.')
            ->forModel(SeedCategory::class)
            ->sourceRecords([
                ['raw_name' => 'tech'],
                ['raw_name' => 'science'],
                ['raw_name' => 'art'],
            ])
            ->createRecords();
    }

    public function sanitizedImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('sanitizedImport')
            ->prompt('Transform this row into a SeedCategory.')
            ->forModel(SeedCategory::class)
            ->sourceRecords([['raw' => 1]])
            ->sanitize(new StripTagsSanitizer)
            ->createRecords();
    }

    public function enrichCategoriesAction(): AiGenerateAction
    {
        return AiGenerateAction::make('enrichCategories')
            ->prompt('Improve the slug field of this category.')
            ->forModel(SeedCategory::class)
            ->sourceRecords(fn () => SeedCategory::all())
            ->updateRecords();
    }

    public function updateWithoutRecordsAction(): AiGenerateAction
    {
        return AiGenerateAction::make('updateWithoutRecords')
            ->prompt('x')
            ->forModel(SeedCategory::class)
            ->updateRecords();   // missing ->sourceRecords() — invalid
    }

    public function bothTerminalsAction(): AiGenerateAction
    {
        return AiGenerateAction::make('bothTerminals')
            ->prompt('x')
            ->forModel(SeedCategory::class)
            ->sourceRecords([['x' => 1]])
            ->createRecords()
            ->updateRecords();   // mutually exclusive
    }

    public function createWithoutModelAction(): AiGenerateAction
    {
        return AiGenerateAction::make('createWithoutModel')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['records' => $s->array()->items($s->object(['name' => $s->string()]))])
            ->createRecords();   // requires forModel
    }

    public function importWithRowPromptAction(): AiGenerateAction
    {
        return AiGenerateAction::make('importWithRowPrompt')
            ->prompt(fn (array $rows) => 'Process these rows: '.implode(', ', array_column($rows, 'tag')).'.')
            ->forModel(SeedCategory::class)
            ->sourceRecords([
                ['tag' => 'alpha'],
                ['tag' => 'beta'],
            ])
            ->createRecords();
    }

    public function userInputSingleCallAction(): AiGenerateAction
    {
        return AiGenerateAction::make('userInputSingleCall')
            ->userInput(UserInput::make()->fields([Textarea::make('focus')]))
            ->prompt(fn (array $userInput) => 'Generate for focus: '.($userInput['focus'] ?? 'none'))
            ->outputSchema(fn ($s) => ['x' => $s->string()])
            ->handleUsing(fn (array $data, array $userInput, $livewire) => $livewire->handledData = [
                'data' => $data,
                'userInput' => $userInput,
            ]);
    }

    public function userInputCreateRecordsLoopAction(): AiGenerateAction
    {
        return AiGenerateAction::make('userInputCreateRecordsLoop')
            ->userInput(UserInput::make()->fields([Textarea::make('focus')]))
            ->forModel(SeedCategory::class)
            ->prompt(fn (array $rows, array $userInput) => 'Process '.count($rows).' rows with focus: '.($userInput['focus'] ?? 'none'))
            ->sourceRecords([['name' => 'A', 'slug' => 'a'], ['name' => 'B', 'slug' => 'b']])
            ->createRecords();
    }

    public function userInputSourceRecordsClosureAction(): AiGenerateAction
    {
        return AiGenerateAction::make('userInputSourceRecordsClosure')
            ->userInput(UserInput::make()->fields([Textarea::make('count_hint')]))
            ->forModel(SeedCategory::class)
            ->prompt('Process.')
            ->sourceRecords(function (array $userInput) {
                $count = (int) ($userInput['count_hint'] ?? 1);

                return array_map(static fn (int $i): array => ['name' => "Row{$i}", 'slug' => "row-{$i}"], range(1, $count));
            })
            ->createRecords();
    }

    public function noUserInputAction(): AiGenerateAction
    {
        return AiGenerateAction::make('noUserInput')
            ->prompt('Static prompt.')
            ->outputSchema(fn ($s) => ['x' => $s->string()])
            ->handleUsing(fn (array $data, $livewire) => $livewire->handledData = $data);
    }

    public function staticAttachmentsAction(): AiGenerateAction
    {
        return AiGenerateAction::make('staticAttachments')
            ->attachments(fn () => Image::fromUrl('https://example.com/seed.png'))
            ->prompt('Describe the seed image.')
            ->outputSchema(fn ($s) => ['description' => $s->string()])
            ->handleUsing(fn (array $data, $livewire) => $livewire->handledData = $data);
    }

    public function userInputAttachmentAction(): AiGenerateAction
    {
        return AiGenerateAction::make('userInputAttachment')
            ->userInput(UserInput::make()->fields([Textarea::make('csv_path')]))
            ->attachmentFromUserInput('csv_path')
            ->prompt('Process the attached CSV.')
            ->outputSchema(fn ($s) => ['ok' => $s->string()])
            ->handleUsing(fn (array $data, $livewire) => $livewire->handledData = $data);
    }

    public function parentFormAttachmentAction(): AiGenerateAction
    {
        return AiGenerateAction::make('parentFormAttachment')
            ->attachmentField('upload')
            ->prompt('Process the form-supplied file.')
            ->outputSchema(fn ($s) => ['ok' => $s->string()])
            ->handleUsing(fn (array $data, $livewire) => $livewire->handledData = $data);
    }

    public function userInputAttachmentRecordsLoopAction(): AiGenerateAction
    {
        return AiGenerateAction::make('userInputAttachmentRecordsLoop')
            ->userInput(UserInput::make()->fields([Textarea::make('csv_path')]))
            ->attachmentFromUserInput('csv_path')
            ->forModel(SeedCategory::class)
            ->prompt('Process the records below using the attached CSV.')
            ->sourceRecords([['name' => 'A', 'slug' => 'a'], ['name' => 'B', 'slug' => 'b'], ['name' => 'C', 'slug' => 'c']])
            ->createRecords();
    }

    public function batchedUpdateAction(): AiGenerateAction
    {
        return AiGenerateAction::make('batchedUpdate')
            ->forModel(SeedCategory::class)
            ->prompt('Update the records below.')
            ->sourceRecords(fn () => SeedCategory::all())
            ->batchSize(10)
            ->updateRecords();
    }

    public function batchedCreateFromSourceAction(): AiGenerateAction
    {
        return AiGenerateAction::make('batchedCreateFromSource')
            ->forModel(SeedCategory::class)
            ->prompt('Create the records below.')
            ->sourceRecords([
                ['name' => 'A', 'slug' => 'a'],
                ['name' => 'B', 'slug' => 'b'],
                ['name' => 'C', 'slug' => 'c'],
            ])
            ->batchSize(10)
            ->createRecords();
    }

    public function batchedSmallBatchAction(): AiGenerateAction
    {
        // batchSize=1 — same batched code path with batches of one.
        return AiGenerateAction::make('batchedSmallBatch')
            ->forModel(SeedCategory::class)
            ->prompt(fn (array $rows) => 'Processing batch of '.count($rows).'.')
            ->sourceRecords([
                ['name' => 'X', 'slug' => 'x'],
                ['name' => 'Y', 'slug' => 'y'],
                ['name' => 'Z', 'slug' => 'z'],
            ])
            ->batchSize(1)
            ->createRecords();
    }

    public function batchedRowClosureAction(): AiGenerateAction
    {
        // Intentionally declares $row — should throw LogicException at execute.
        return AiGenerateAction::make('batchedRowClosure')
            ->forModel(SeedCategory::class)
            ->prompt(fn (array $row) => "Process {$row['name']}.")
            ->sourceRecords([['name' => 'A', 'slug' => 'a']])
            ->batchSize(10)
            ->createRecords();
    }

    public function seedCategoriesCreateAction(): AiGenerateAction
    {
        // Single-call createRecords (no sourceRecords) — exercises handleSingleCallResponse create path.
        return AiGenerateAction::make('seedCategoriesCreate')
            ->prompt('Parse the input into categories.')
            ->forModel(SeedCategory::class)
            ->count(2)
            ->createRecords();
    }

    public function trackedUpdateCaptureAction(): AiGenerateAction
    {
        // Tracked update run: PK identifiers + Model inputs land in solaris_batch_problems.
        return AiGenerateAction::make('trackedUpdateCapture')
            ->forModel(SeedCategory::class)
            ->only(['slug'])
            ->sourceRecords(fn () => SeedCategory::all())
            ->batchSize(10)
            ->prompt(fn (array $rows) => 'Process.')
            ->trackBatchRuns()
            ->updateRecords();
    }

    public function seedCategoriesCreateCaptureAction(): AiGenerateAction
    {
        return AiGenerateAction::make('seedCategoriesCreateCapture')
            ->prompt('Parse the input into categories.')
            ->forModel(SeedCategory::class)
            ->count(2)
            ->createRecords();
    }

    public function throwingCompletionAction(): AiGenerateAction
    {
        // First handler throws; the runner report()s it and continues to the
        // second handler (the framework notification), so the run still notifies.
        return AiGenerateAction::make('throwingCompletion')
            ->forModel(SeedCategory::class)
            ->only(['name', 'slug'])
            ->sourceRecords([['name' => 'A', 'slug' => 'a']])
            ->batchSize(10)
            ->prompt(fn (array $rows) => 'x')
            ->onCompletion([ThrowingHandler::class, NotifyOnBatchCompletion::class])
            ->createRecords();
    }

    public function crossBatchCaptureAction(): AiGenerateAction
    {
        return AiGenerateAction::make('crossBatchCapture')
            ->forModel(SeedCategory::class)
            ->only(['name', 'slug'])
            ->sourceRecords([
                ['name' => 'A', 'slug' => 'a'],
                ['name' => 'B', 'slug' => 'b'],
                ['name' => 'C', 'slug' => 'c'],
                ['name' => 'D', 'slug' => 'd'],
            ])
            ->batchSize(2)
            ->prompt(fn (array $rows) => 'x')
            ->createRecords();
    }

    public function singleCallRowClosureAction(): AiGenerateAction
    {
        // Illegal $row (singular) on the single-call path — must throw at execute.
        return AiGenerateAction::make('singleCallRowClosure')
            ->forModel(SeedCategory::class)
            ->count(1)
            ->prompt(fn (array $row) => "Make {$row['x']}")
            ->handleUsing(fn () => null);
    }

    public function closureBatchSizeAction(): AiGenerateAction
    {
        return AiGenerateAction::make('closureBatchSize')
            ->forModel(SeedCategory::class)
            ->only(['name', 'slug'])
            ->userInput(UserInput::make()->fields([Textarea::make('size')]))
            ->sourceRecords([
                ['name' => 'A', 'slug' => 'a'],
                ['name' => 'B', 'slug' => 'b'],
                ['name' => 'C', 'slug' => 'c'],
                ['name' => 'D', 'slug' => 'd'],
            ])
            ->batchSize(fn (array $userInput) => (int) ($userInput['size'] ?? 10))
            ->prompt(fn (array $rows) => 'x')
            ->createRecords();
    }

    public function zeroBatchSizeAction(): AiGenerateAction
    {
        return AiGenerateAction::make('zeroBatchSize')
            ->forModel(SeedCategory::class)
            ->only(['name', 'slug'])
            ->sourceRecords([['name' => 'A', 'slug' => 'a']])
            ->batchSize(0)
            ->prompt(fn (array $rows) => 'x')
            ->createRecords();
    }

    public function builderSourceAction(): AiGenerateAction
    {
        return AiGenerateAction::make('builderSource')
            ->forModel(SeedCategory::class)
            ->only(['slug'])
            ->sourceRecords(fn () => SeedCategory::query()->orderBy('id'))   // Builder → ->get()
            ->batchSize(10)
            ->prompt(fn (array $rows) => 'x')
            ->updateRecords();
    }

    public function invalidSourceTypeAction(): AiGenerateAction
    {
        return AiGenerateAction::make('invalidSourceType')
            ->forModel(SeedCategory::class)
            ->only(['slug'])
            ->sourceRecords(fn () => 'not-a-valid-source')   // unsupported type
            ->prompt(fn (array $rows) => 'x')
            ->updateRecords();
    }

    public function trackedImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('trackedImport')
            ->forModel(SeedCategory::class)
            ->only(['name', 'slug'])
            ->sourceRecords([
                ['name' => 'A', 'slug' => 'a'],
                ['name' => 'B', 'slug' => 'b'],
                ['name' => 'C', 'slug' => 'c'],
            ])
            ->batchSize(10)
            ->prompt(fn (array $rows) => 'Process '.count($rows).' rows.')
            ->trackBatchRuns()
            ->createRecords();
    }

    public function queuedImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedImport')
            ->forModel(SeedCategory::class)
            ->prompt(fn (array $rows) => 'Create '.count($rows).' rows.')
            ->sourceRecords([
                ['name' => 'A', 'slug' => 'a'],
                ['name' => 'B', 'slug' => 'b'],
                ['name' => 'C', 'slug' => 'c'],
            ])
            ->batchSize(2)
            ->trackBatchRuns()
            ->queued()
            ->createRecords();
    }

    public function hookedImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('hookedImport')
            ->forModel(SeedCategory::class)
            ->prompt('Create the records below.')
            ->sourceRecords([['name' => 'A', 'slug' => 'a'], ['name' => 'B', 'slug' => 'b']])
            ->batchSize(10)
            ->createRecords()
            ->afterWritten(RecordingAfterWritten::class);
    }

    public function hookedChunkUpdateAction(): AiGenerateAction
    {
        return AiGenerateAction::make('hookedChunkUpdate')
            ->forModel(SeedCategory::class)
            ->prompt('Update the records below.')
            ->sourceRecords(fn () => SeedCategory::all())
            ->batchSize(10)
            ->updateRecords()
            ->afterChunkWritten(RecordingAfterChunkWritten::class);
    }

    public function hookedFromScratchAction(): AiGenerateAction
    {
        return AiGenerateAction::make('hookedFromScratch')
            ->prompt('Generate categories.')
            ->forModel(SeedCategory::class)
            ->count(2)
            ->createRecords()
            ->afterWritten(RecordingAfterWritten::class);
    }

    public function hookWithoutTerminalAction(): AiGenerateAction
    {
        return AiGenerateAction::make('hookWithoutTerminal')
            ->prompt('x')
            ->forModel(SeedCategory::class)
            ->handleUsing(fn () => null)
            ->afterWritten(RecordingAfterWritten::class);
    }

    public function queuedClosureHookAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedClosureHook')
            ->forModel(SeedCategory::class)
            ->prompt('x')
            ->sourceRecords([['name' => 'A', 'slug' => 'a']])
            ->queued()
            ->createRecords()
            ->afterWritten(fn () => null);
    }

    public function queuedHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedHandler')
            ->prompt('x')
            ->forModel(SeedCategory::class)
            ->queued()
            ->handleUsing(fn () => null);   // handler-mode + queued → invalid
    }

    public function queuedPdfImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedPdfImport')
            ->forModel(SeedCategory::class)
            ->prompt('Extract products from the attached PDF.')
            ->attachments(fn () => Document::fromStorage('invoices/list.pdf', 'local'))
            ->count(1)
            ->trackBatchRuns()
            ->queued()
            ->createRecords();
    }

    public function completionInlineAction(): AiGenerateAction
    {
        return AiGenerateAction::make('completionInline')
            ->forModel(SeedCategory::class)
            ->prompt(fn (array $rows) => 'Process.')
            ->sourceRecords([['name' => 'A', 'slug' => 'a'], ['name' => 'B', 'slug' => 'b']])
            ->batchSize(10)
            ->onCompletion(RecordingHandler::class)
            ->createRecords();
    }

    public function liveImportAction(): AiGenerateAction
    {
        return AiGenerateAction::make('liveImport')
            ->forModel(SeedCategory::class)
            ->prompt(fn (array $rows) => 'Process.')
            ->sourceRecords([['name' => 'A', 'slug' => 'a']])
            ->queued()
            ->liveBatchUpdates()
            ->createRecords();
    }

    // ── Spec 52: per-row / per-chunk handlers ────────────────────

    public function rowHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowHandler')
            ->prompt('Flag implausible values.')
            ->outputSchema(fn ($schema) => [
                'plausible' => $schema->boolean()->required(),
                'reason' => $schema->string()->required(),
            ])
            ->sourceRecords([['label' => 'Height', 'value' => '3m'], ['label' => 'Age', 'value' => '400']])
            ->batchSize(10)
            ->handleUsing(function ($result) {
                self::$handled[] = $result;
            });
    }

    public function rowHandlerInjectionsAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowHandlerInjections')
            ->prompt('Flag implausible values.')
            ->outputSchema(fn ($schema) => [
                'plausible' => $schema->boolean()->required(),
                'reason' => $schema->string()->required(),
            ])
            ->userInput(UserInput::make()->fields([Textarea::make('note')]))
            ->sourceRecords([['label' => 'Height', 'value' => '3m']])
            ->handleUsing(function (array $output, mixed $source, array $attachments, array $userInput, RowResult $anything) {
                self::$handled[] = compact('output', 'source', 'attachments', 'userInput', 'anything');
            });
    }

    public function queuedRowHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedRowHandler')
            ->prompt('Flag implausible values.')
            ->outputSchema(fn ($schema) => [
                'plausible' => $schema->boolean()->required(),
                'reason' => $schema->string()->required(),
            ])
            ->sourceRecords([['label' => 'A'], ['label' => 'B'], ['label' => 'C']])
            ->batchSize(2)
            ->queued()
            ->handleUsing(RecordingRowHandler::class);
    }

    public function queuedClosureRowHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedClosureRowHandler')
            ->prompt('x')
            ->outputSchema(fn ($schema) => ['plausible' => $schema->boolean()->required()])
            ->sourceRecords([['label' => 'A']])
            ->queued()
            ->handleUsing(fn ($result) => null);
    }

    public function chunkHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('chunkHandler')
            ->prompt('Flag implausible values.')
            ->forModel(SeedCategory::class)
            ->only(['name', 'slug'])
            ->sourceRecords([['name' => 'A', 'slug' => 'a'], ['name' => 'B', 'slug' => 'b'], ['name' => 'C', 'slug' => 'c']])
            ->batchSize(2)
            ->handleChunkUsing(function (array $rows, array $userInput) {
                self::$handled[] = ['rows' => $rows, 'userInput' => $userInput];
            });
    }

    public function classRowHandlerWithoutSourceAction(): AiGenerateAction
    {
        return AiGenerateAction::make('classRowHandlerWithoutSource')
            ->prompt('x')
            ->outputSchema(fn ($schema) => ['plausible' => $schema->boolean()->required()])
            ->handleUsing(RecordingRowHandler::class);
    }

    public function chunkHandlerWithoutSourceAction(): AiGenerateAction
    {
        return AiGenerateAction::make('chunkHandlerWithoutSource')
            ->prompt('x')
            ->outputSchema(fn ($schema) => ['plausible' => $schema->boolean()->required()])
            ->handleChunkUsing(fn (array $rows) => null);
    }

    public function rowAndChunkHandlerAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowAndChunkHandler')
            ->prompt('x')
            ->outputSchema(fn ($schema) => ['plausible' => $schema->boolean()->required()])
            ->sourceRecords([['label' => 'A']])
            ->handleUsing(fn ($result) => null)
            ->handleChunkUsing(fn (array $rows) => null);
    }

    public function chunkHandlerAndCreateAction(): AiGenerateAction
    {
        return AiGenerateAction::make('chunkHandlerAndCreate')
            ->prompt('x')
            ->forModel(SeedCategory::class)
            ->sourceRecords([['name' => 'A', 'slug' => 'a']])
            ->handleChunkUsing(fn (array $rows) => null)
            ->createRecords();
    }

    public function rowHandlerWithAfterWrittenAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowHandlerWithAfterWritten')
            ->prompt('x')
            ->outputSchema(fn ($schema) => ['plausible' => $schema->boolean()->required()])
            ->sourceRecords([['label' => 'A']])
            ->handleUsing(fn ($result) => null)
            ->afterWritten(RecordingAfterWritten::class);
    }

    public function rowHandlerRowParamAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowHandlerRowParam')
            ->prompt('x')
            ->outputSchema(fn ($schema) => ['plausible' => $schema->boolean()->required()])
            ->sourceRecords([['label' => 'A']])
            ->handleUsing(fn ($row) => null);
    }

    // ── Spec 53: one call per row ────────────────────────────────

    public function proposeBookingsAction(): AiGenerateAction
    {
        return AiGenerateAction::make('proposeBookings')
            ->prompt('Propose a booking for this invoice.')
            ->outputSchema(fn ($s) => [
                'account' => $s->string()->required(),
                'amount' => $s->number()->required(),
            ])
            ->attachments(fn () => Document::fromString('vat rules', 'text/plain'))
            ->sourceRecords(fn (array $userInput) => collect(['invoices/a.pdf', 'invoices/b.pdf'])->map(fn ($path) => ['path' => $path]))
            ->onePerCall()
            ->rowAttachments(fn (array $source) => [Document::fromStorage($source['path'], 'local')])
            ->handleUsing(function (RowResult $result) {
                self::$handled[] = $result;
            });
    }

    public function queuedProposeBookingsAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedProposeBookings')
            ->prompt('Propose a booking for this invoice.')
            ->outputSchema(fn ($s) => [
                'account' => $s->string()->required(),
                'amount' => $s->number()->required(),
            ])
            ->sourceRecords(fn (array $userInput) => collect(['invoices/a.pdf', 'invoices/b.pdf', 'invoices/c.pdf'])->map(fn ($path) => ['path' => $path]))
            ->onePerCall()
            ->rowAttachments(fn (array $source) => [Document::fromStorage($source['path'], 'local')])
            ->handleUsing(RecordingRowHandler::class)
            ->queued();
    }

    public function rowAttachmentsInjectionsAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowAttachmentsInjections')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required()])
            ->userInput(UserInput::make()->fields([Textarea::make('note')]))
            ->sourceRecords([['label' => 'A'], ['label' => 'B']])
            ->onePerCall()
            ->rowAttachments(function (array $source, array $userInput) {
                self::$handled[] = compact('source', 'userInput');

                return Document::fromString('doc-'.$source['label'], 'text/plain');
            })
            ->handleUsing(fn ($result) => null);
    }

    public function onePerCallCreateAction(): AiGenerateAction
    {
        return AiGenerateAction::make('onePerCallCreate')
            ->prompt('Name it.')
            ->forModel(SeedCategory::class)
            ->sourceRecords([['name' => 'a'], ['name' => 'b']])
            ->onePerCall()
            ->createRecords();
    }

    public function closureOnePerCallAction(): AiGenerateAction
    {
        return AiGenerateAction::make('closureOnePerCall')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required()])
            ->userInput(UserInput::make()->fields([Textarea::make('note')]))
            ->sourceRecords([['label' => 'A'], ['label' => 'B']])
            ->onePerCall(fn (array $userInput) => ($userInput['note'] ?? null) === 'each')
            ->handleUsing(function (RowResult $result) {
                self::$handled[] = $result;
            });
    }

    public function onePerCallWithBatchSizeAction(): AiGenerateAction
    {
        return AiGenerateAction::make('onePerCallWithBatchSize')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required()])
            ->sourceRecords([['label' => 'A']])
            ->batchSize(5)
            ->onePerCall()
            ->handleUsing(fn ($result) => null);
    }

    public function onePerCallWithoutSourceAction(): AiGenerateAction
    {
        return AiGenerateAction::make('onePerCallWithoutSource')
            ->prompt('x')
            ->forModel(SeedCategory::class)
            ->onePerCall()
            ->createRecords();
    }

    public function rowAttachmentsWithoutOnePerCallAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowAttachmentsWithoutOnePerCall')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required()])
            ->sourceRecords([['label' => 'A']])
            ->rowAttachments(fn (array $source) => [])
            ->handleUsing(fn ($result) => null);
    }

    public function rowAttachmentsRowParamAction(): AiGenerateAction
    {
        return AiGenerateAction::make('rowAttachmentsRowParam')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required()])
            ->sourceRecords([['label' => 'A']])
            ->onePerCall()
            ->rowAttachments(fn (array $row) => [])
            ->handleUsing(fn ($result) => null);
    }

    public function onePerCallThrowingPromptAction(): AiGenerateAction
    {
        return AiGenerateAction::make('onePerCallThrowingPrompt')
            ->prompt(fn (array $rows): string => $rows[0]['label'] === 'B' ? throw new \RuntimeException('bad prompt') : 'x')
            ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required()])
            ->sourceRecords([['label' => 'A'], ['label' => 'B']])
            ->onePerCall()
            ->handleUsing(function (RowResult $result) {
                self::$handled[] = $result;
            });
    }

    public function queuedAllRowsFailAtDispatchAction(): AiGenerateAction
    {
        return AiGenerateAction::make('queuedAllRowsFailAtDispatch')
            ->prompt('x')
            ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required()])
            ->sourceRecords([['label' => 'A'], ['label' => 'B']])
            ->onePerCall()
            ->rowAttachments(fn (array $source) => throw new \RuntimeException('no pdf'))
            ->handleUsing(RecordingRowHandler::class)
            ->queued();
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }
}
