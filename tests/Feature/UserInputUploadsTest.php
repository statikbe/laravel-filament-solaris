<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\UploadReviewGenerateComponent;

/*
 * Uploads in the user input reach the AI as attachments only: the prompt leaves
 * them out, what is stored on a run or put on the queue has an empty array for
 * each, and code in the same request still gets the upload object.
 */

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingStagedRunConfigurator::reset();
    RecordingRowHandler::reset();
    Storage::fake('local');

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    $laravel = dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations';
    if (! Schema::hasTable('job_batches')) {
        foreach (glob($laravel.'/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require dirname(__DIR__, 2).'/vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingStagedRunConfigurator::reset();
    RecordingRowHandler::reset();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** One generated record, as the fake answers a call. */
function uploadRunResponse(): array
{
    return ['records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A company']], 'failed' => []];
}

/** @return array{documents: array<int, UploadedFile>, tone: string} */
function userInputWithUpload(): array
{
    return ['documents' => [createTempUploadedFile('a.pdf', 'application/pdf', '%PDF-1.4 a')], 'tone' => 'formal'];
}

/** Submit an action's modal with two uploads as user 1, who may review the run. */
function submitUploads(string $action, array $input = ['tone' => 'formal']): SolarisBatchRun
{
    $user = new User;
    $user->id = 1;
    test()->actingAs($user);
    RecordingStagedRunConfigurator::$reviewers = ['1'];
    AiGenerateAction::fakeEach([uploadRunResponse()]);

    Livewire::test(UploadReviewGenerateComponent::class)->callAction($action, [
        'documents' => [
            UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 a'),
            UploadedFile::fake()->createWithContent('b.pdf', '%PDF-1.4 b'),
        ],
        ...$input,
    ]);

    return SolarisBatchRun::sole();
}

it('stages a review its own user can open, with the uploads as files', function (string $action) {
    $run = submitUploads($action);

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['review']['config'])->toBeString()
        ->and($run->meta['review']['blockers'])->toBe([])
        ->and($run->meta['userInput'])->toBe(['documents' => [[], []], 'tone' => 'formal'])
        ->and($run->canReview(auth()->user()))->toBeTrue()
        ->and(Storage::disk('local')->files("solaris-reviews/{$run->id}"))->toHaveCount(2);

    AiGenerateAction::assertPrompted(fn ($prompt): bool => $prompt->attachments->count() === 2
        && str_contains($prompt->prompt, "## User context\n```json\n{\n    \"tone\": \"formal\"\n}\n```")
        && ! str_contains($prompt->prompt, 'documents'));
})->with(['inline' => 'importDocuments', 'queued' => 'queuedImportDocuments']);

it('refines and approves a run whose closures read the uploads', function (string $action, string $instruction) {
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => str_contains($action, 'escribe')
        ? $generator->prompt(UploadReviewGenerateComponent::pagesPrompt(...))
        : $generator;
    $run = submitUploads($action);
    expect($run->status)->toBe(BatchRunStatus::Staged);
    $row = $run->stagedRecords()->sole();
    $row->addDraftComment('Shorter');

    // The review in the overlay, as opened again on the page the run was staged on.
    $page = Livewire::test(UploadReviewGenerateComponent::class)
        ->mountAction($action)
        ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id]);
    $review = fn (string $operation) => $page->callMountedAction(['reviewRunId' => $run->id, 'reviewOperation' => $operation, 'reviewMessage' => null])
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: $operation, ok: true);

    AiGenerateAction::fakeEach([['records' => [['_row' => $row->id, 'name' => 'Acme', 'description' => 'Firm']], 'failed' => []]]);
    $review('refine');

    AiGenerateAction::assertPrompted(function ($prompt) use ($instruction): bool {
        $sent = $prompt->agent->instructions()."\n".$prompt->prompt;

        return str_contains($sent, '"_comment": "Shorter"')
            && str_contains($sent, $instruction)
            && str_contains($sent, '"tone": "formal"')
            && ! str_contains($sent, '"documents"');
    });

    $review('commit');

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(SeedCategory::query()->pluck('description', 'name')->all())->toBe(['Acme' => 'Firm']);
})->with([
    'count, inline' => ['countDocuments', 'Invent categories.'],
    'count, queued' => ['queuedCountDocuments', 'Invent categories.'],
    'prompt, inline' => ['describeDocuments', 'Read the 2 pages.'],
    'prompt, queued' => ['queuedDescribeDocuments', 'Read the 2 pages.'],
]);

it('has no user context in the prompt when the user only uploaded files', function () {
    $run = submitUploads('importDocuments', []);

    expect($run->meta['userInput']['documents'])->toBe([[], []]);

    AiGenerateAction::assertPrompted(fn ($prompt): bool => ! str_contains($prompt->prompt, '## User context'));
});

it('sends a single upload to the AI', function () {
    AiGenerateAction::fakeEach([uploadRunResponse()]);

    Livewire::test(UploadReviewGenerateComponent::class)->callAction('importDocument', [
        'document' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 a'),
    ]);

    AiGenerateAction::assertPrompted(fn ($prompt): bool => $prompt->attachments->count() === 1
        && $prompt->attachments->first()->content() === '%PDF-1.4 a'
        && ! str_contains($prompt->prompt, '## User context'));
});

it('leaves uploads out of the prompt of a single call', function () {
    AiGenerateAction::fake(['title' => 'x']);
    $received = null;

    AiGenerateAction::make('single')
        ->prompt('Read it.')
        ->outputSchema(fn (JsonSchemaTypeFactory $schema): array => ['title' => $schema->string()])
        ->handleUsing(function (array $data, array $userInput) use (&$received): void {
            $received = $userInput;
        })
        ->execute($input = userInputWithUpload());

    expect($received)->toBe($input);
    AiGenerateAction::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '"tone": "formal"')
        && ! str_contains($prompt->prompt, 'documents'));
});

it('runs a tracked inline run: closures get the upload, the run and the summary do not hold it', function () {
    AiGenerator::fake(uploadRunResponse());
    $input = userInputWithUpload();
    $seenByPrompt = $seenByHandler = null;

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from([['name' => 'Acme']])->userInput($input))
        ->prompt(function (array $rows, array $userInput) use (&$seenByPrompt): string {
            $seenByPrompt = $userInput;

            return 'Describe.';
        })
        ->resultsTo(Handle::using(function (RowResult $row) use (&$seenByHandler): void {
            $seenByHandler = $row->userInput;
        }))
        ->runInline(Inline::make()->track());

    expect($seenByPrompt)->toBe($input)
        ->and($seenByHandler)->toBe($input)
        ->and(SolarisBatchRun::sole()->meta['userInput'])->toBe(['documents' => [[]], 'tone' => 'formal'])
        ->and($summary->succeeded)->toBe(1)
        // Completion handlers may put the summary on the queue: it has to serialise.
        ->and(unserialize(serialize($summary))->userInput)->toBe(['documents' => [[]], 'tone' => 'formal']);

    AiGenerator::assertCalledWithUserInput(fn (array $userInput): bool => $userInput === $input);
});

it('runs a plain queued run with an upload in the user input', function (Closure $destination) {
    AiGenerator::fake(uploadRunResponse());

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from([['name' => 'Acme']])->userInput(userInputWithUpload()))
        ->prompt('Describe.')
        ->resultsTo($destination())
        ->runQueued();

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->meta['userInput'])->toBe(['documents' => [[]], 'tone' => 'formal']);
})->with([
    'write-back' => fn () => Create::records(),
    'handler' => fn () => Handle::using(RecordingRowHandler::class),
]);

it('stages a queued run whose config carries the user input', function () {
    AiGenerator::fake(uploadRunResponse());

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from([['name' => 'Acme']])->userInput(userInputWithUpload()))
        ->prompt('Describe.')
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->stageQueued();

    expect($run->refresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['userInput'])->toBe(['documents' => [[]], 'tone' => 'formal']);
});

it('gives a handler on a worker the stored input, with an empty array per upload', function () {
    AiGenerator::fake(uploadRunResponse());

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from([['name' => 'Acme']])->userInput(userInputWithUpload()))
        ->prompt('Describe.')
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->runQueued();

    expect(RecordingRowHandler::$received)->toHaveCount(1)
        ->and(RecordingRowHandler::$received[0]->userInput)->toBe(['documents' => [[]], 'tone' => 'formal']);
});
