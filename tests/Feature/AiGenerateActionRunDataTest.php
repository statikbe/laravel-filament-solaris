<?php

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\LocalImage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Statikbe\FilamentSolaris\Support\UserInput;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Concerns\WithReviewsPanel;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordPageGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RunDataGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 70 on the action: ->runData(), ->fixedAttributes(), and a handler class
 * that queues without ->sourceRecords().
 */

uses(WithReviewsPanel::class);

beforeEach(function () {
    Sleep::fake();
    Storage::fake('local');
    AiGenerateActionFake::reset();
    RecordingChunkHandler::reset();
    RecordingAfterWritten::reset();
    RecordingStagedRunConfigurator::reset();
    StagedRunReviewUrl::resolveUsing(null);
    RunDataGenerateComponent::$makeAction = null;

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });

    $laravel = dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations';
    if (! Schema::hasTable('job_batches')) {
        foreach (glob($laravel.'/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
    Schema::dropIfExists('users');
    foreach (glob($laravel.'/*_create_users_table.php') as $file) {
        (include $file)->up();
    }
    if (! Schema::hasTable('notifications')) {
        foreach (glob($laravel.'/notifications/*_create_notifications_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingChunkHandler::reset();
    RecordingAfterWritten::reset();
    RecordingStagedRunConfigurator::reset();
    StagedRunReviewUrl::resolveUsing(null);
    RunDataGenerateComponent::$makeAction = null;
    RecordPageGenerateComponent::$makeAction = null;
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** Reads categories from the input; the test adds the destination. */
function rdImport(string $name = 'importRows'): AiGenerateAction
{
    return AiGenerateAction::make($name)
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->extract()
        ->prompt('Read the categories.');
}

/** @return array<string, mixed> one generated row, as the fake answers a call */
function rdResponse(string $name = 'Acme'): array
{
    return ['records' => [['_index' => 0, 'name' => $name, 'description' => 'A']], 'failed' => []];
}

/**
 * Call the action, built by `$make` on every request, on a row of the page as user 1.
 *
 * @param  Closure(): AiGenerateAction  $make
 * @param  array<string, mixed>  $data
 */
function rdCallOnRow(Closure $make, SeedCategory $record, array $data = []): Testable
{
    $user = NotifiableUser::query()->find(1)
        ?? NotifiableUser::create(['id' => 1, 'name' => 'User 1', 'email' => 'user1@x.test', 'password' => 'x']);
    test()->actingAs($user);
    RecordingStagedRunConfigurator::$reviewers = ['1'];
    RunDataGenerateComponent::$makeAction = $make;

    return Livewire::test(RunDataGenerateComponent::class)
        ->callAction(TestAction::make($make()->getName())->table($record), $data);
}

function rdUseReviewsPanel(): void
{
    Filament::setCurrentPanel(Filament::getPanel('reviews'));
    Filament::setTenant(null, isQuiet: true);
}

function rdApproveOnPage(SolarisBatchRun $run): void
{
    Livewire::test(ReviewRun::class, ['run' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);
}

function rdList(): SeedCategory
{
    return SeedCategory::query()->create(['name' => 'List', 'slug' => 'first']);
}

// ── The closures ─────────────────────────────────────────────────

it('gives the closures the record, the page and the user input, once per run', function (bool $queued) {
    $calls = new ArrayObject;
    $list = rdList();
    AiGenerateAction::fakeEach([rdResponse()]);

    rdCallOnRow(
        fn () => rdImport()
            ->userInput(UserInput::make()->fields([TextInput::make('tone')]))
            ->createRecords()
            ->queued($queued)
            ->afterWritten(RecordingAfterWritten::class)
            ->runData(function (SeedCategory $record, $livewire, array $userInput) use ($calls): array {
                $calls[] = 'runData';

                return ['list_id' => $record->id, 'page' => $livewire::class, 'tone' => $userInput['tone']];
            })
            ->fixedAttributes(function (SeedCategory $record, $livewire, array $userInput) use ($calls): array {
                $calls[] = 'fixedAttributes';

                return ['slug' => $record->slug.'-'.class_basename($livewire).'-'.$userInput['tone']];
            }),
        $list,
        ['tone' => 'formal'],
    );

    expect($calls->getArrayCopy())->toEqualCanonicalizing(['runData', 'fixedAttributes'])
        ->and(RecordingAfterWritten::$received)->toHaveCount(1)
        ->and(RecordingAfterWritten::$received[0]->runData)->toBe(['list_id' => $list->id, 'page' => RunDataGenerateComponent::class, 'tone' => 'formal'])
        ->and(SeedCategory::query()->where('name', 'Acme')->sole()->slug)->toBe('first-RunDataGenerateComponent-formal');
})->with(['inline' => false, 'queued' => true]);

it('takes plain arrays, also with source rows', function (bool $queued) {
    AiGenerateAction::fakeEach([rdResponse()]);

    AiGenerateAction::make('describe')
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->sourceRecords([['name' => 'Acme']])
        ->prompt('Describe.')
        ->createRecords()
        ->queued($queued)
        ->runData(['list_id' => 5])
        ->fixedAttributes(['slug' => 'mine'])
        ->afterWritten(RecordingAfterWritten::class)
        ->execute();

    expect(SeedCategory::sole()->slug)->toBe('mine')
        ->and(RecordingAfterWritten::$received[0]->runData)->toBe(['list_id' => 5]);
})->with(['inline' => false, 'queued' => true]);

it('refuses a closure that returns no array, before any run or AI call', function (string $setter, bool $source, bool $queued) {
    AiGenerateAction::fakeEach([rdResponse()]);

    $action = AiGenerateAction::make('x')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->prompt('x')
        ->createRecords()
        ->queued($queued)
        ->{$setter}(fn () => 5);

    if ($source) {
        $action->sourceRecords([['name' => 'Acme']]);
    }

    expect(fn () => $action->execute())
        ->toThrow(RuntimeException::class, "AiGenerateAction ->{$setter}() must be an array or a closure that returns one; got int.");

    expect(SolarisBatchRun::count())->toBe(0);
    AiGenerateAction::assertNotCalled();
})->with(['runData', 'fixedAttributes'])->with(['source rows' => true, 'from scratch' => false])->with(['inline' => false, 'queued' => true]);

// ── Reviews ──────────────────────────────────────────────────────

it('approves in the overlay with the values the run started with', function (bool $queued) {
    StagedRunReviewUrl::resolveUsing(fn (): ?string => null); // no review page: the overlay hosts it
    $calls = new ArrayObject;
    $list = rdList();
    AiGenerateAction::fakeEach([rdResponse()]);

    $page = rdCallOnRow(
        fn () => rdImport()
            ->createRecords()
            ->withPreview()
            ->queued($queued)
            ->afterWritten(RecordingAfterWritten::class)
            ->runData(function (SeedCategory $record) use ($calls): array {
                $calls[] = true;

                return ['list' => $record->slug];
            })
            ->fixedAttributes(function (SeedCategory $record) use ($calls): array {
                $calls[] = true;

                return ['slug' => $record->slug];
            }),
        $list,
    );
    $run = SolarisBatchRun::sole();
    expect($run->status)->toBe(BatchRunStatus::Staged)->and($calls)->toHaveCount(2);

    // The closures would now give another value.
    $list->update(['slug' => 'second']);

    if ($queued) {
        // Staged on the queue: opened from the unfinished reviews step.
        $page = Livewire::test(RunDataGenerateComponent::class)
            ->mountAction(TestAction::make('importRows')->table($list))
            ->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id]);
    }

    $page->callMountedAction(['reviewRunId' => $run->id, 'reviewOperation' => 'commit', 'reviewMessage' => null])
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(SeedCategory::query()->where('name', 'Acme')->sole()->slug)->toBe('first')
        ->and(RecordingAfterWritten::$received[0]->runData)->toBe(['list' => 'first'])
        ->and($calls)->toHaveCount(2);
})->with(['inline' => false, 'queued' => true]);

it('approves on the review page, where there is no record', function (bool $queued) {
    rdUseReviewsPanel();
    $list = rdList();
    AiGenerateAction::fakeEach([rdResponse()]);

    rdCallOnRow(
        fn () => rdImport()
            ->createRecords()
            ->withPreview()
            ->queued($queued)
            ->afterWritten(RecordingAfterWritten::class)
            ->runData(fn (SeedCategory $record): array => ['list' => $record->slug])
            ->fixedAttributes(fn (SeedCategory $record): array => ['slug' => $record->slug]),
        $list,
    );
    $list->update(['slug' => 'second']);

    rdApproveOnPage($run = SolarisBatchRun::sole());

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(SeedCategory::query()->where('name', 'Acme')->sole()->slug)->toBe('first')
        ->and(RecordingAfterWritten::$received[0]->runData)->toBe(['list' => 'first']);
})->with(['inline' => false, 'queued' => true]);

it('imports from a photo with a plain action, from upload to approve on the queue', function () {
    rdUseReviewsPanel();
    $list = rdList();
    AiGenerateAction::fakeEach([rdResponse()]);

    rdCallOnRow(
        fn () => AiGenerateAction::make('importWords')
            ->userInput(UserInput::make()->fields([FileUpload::make('photo')->storeFiles(false)->required()]))
            ->attachmentFromUserInput('photo')
            ->forModel(SeedCategory::class)->only(['name', 'description'])
            ->prompt('Read every printed word on the page.')
            ->extract()
            ->queued()
            ->withPreview()
            ->runData(fn (SeedCategory $record): array => ['word_list_id' => $record->id])
            ->handleUsing(RecordingChunkHandler::class),
        $list,
        ['photo' => UploadedFile::fake()->createWithContent('page.pdf', '%PDF-1.4 page')],
    )->assertHasNoErrors();

    $run = SolarisBatchRun::sole();

    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['staging']['mode'])->toBe(AiGenerator::STAGING_MODE_QUEUED)
        ->and(RecordingChunkHandler::$received)->toBe([]);
    AiGenerateAction::assertPrompted(fn ($prompt): bool => $prompt->attachments->count() === 1
        && ! str_contains($prompt->prompt, 'word_list_id'));

    rdApproveOnPage($run);

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(RecordingChunkHandler::$received)->toHaveCount(1)
        ->and(RecordingChunkHandler::$received[0][0]->output['name'])->toBe('Acme')
        ->and(RecordingChunkHandler::$received[0][0]->runData)->toBe(['word_list_id' => $list->id]);
});

// ── Queue a handler without source rows (spec 70 §3) ─────────────

dataset('queued flags', ['queued()' => false, 'closure flag' => true]);

function rdQueuedFlag(bool $closure): bool|Closure
{
    return $closure ? fn (): bool => true : true;
}

it('queues a handler class without source rows', function (bool $closure) {
    Bus::fake();
    AiGenerateAction::fakeEach([rdResponse()]);

    rdCallOnRow(fn () => rdImport()->handleUsing(RecordingChunkHandler::class)->queued(rdQueuedFlag($closure)), rdList())
        ->assertNotified((string) filament_solaris_trans('notifications.batch_queued'));

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Processing)
        ->and(RecordingChunkHandler::$received)->toBe([]);
    Bus::assertBatchCount(1);
    AiGenerateAction::assertNotCalled();
})->with('queued flags');

it('hands the rows and the run data to a queued handler class on the worker', function () {
    AiGenerateAction::fakeEach([rdResponse()]);

    rdImport()->handleUsing(RecordingChunkHandler::class)->queued()->runData(['list_id' => 5])->execute();

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Completed)
        ->and(RecordingChunkHandler::$received[0][0]->output['name'])->toBe('Acme')
        ->and(RecordingChunkHandler::$received[0][0]->runData)->toBe(['list_id' => 5]);
});

it('stages a handler class without source rows on the queue', function (bool $closure) {
    Bus::fake();
    AiGenerateAction::fakeEach([rdResponse()]);

    rdCallOnRow(fn () => rdImport()->handleUsing(RecordingChunkHandler::class)->withPreview()->queued(rdQueuedFlag($closure)), rdList())
        ->assertNotified((string) filament_solaris_trans('notifications.staging_queued'));

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Staging);
    Bus::assertBatchCount(1);
    AiGenerateAction::assertNotCalled();
})->with('queued flags');

it('runs or stages inline when the closure flag is false', function (bool $preview) {
    AiGenerateAction::fakeEach([rdResponse()]);

    rdCallOnRow(fn () => rdImport()->handleUsing(RecordingChunkHandler::class)->withPreview($preview)->queued(fn (): bool => false), rdList());

    AiGenerateAction::assertCalled();
    expect(RecordingChunkHandler::$received)->toHaveCount($preview ? 0 : 1)
        ->and(SolarisBatchRun::query()->first()?->meta['staging']['mode'] ?? null)->toBeNull();
})->with(['run' => false, 'review' => true]);

it('refuses to queue a closure handler without source rows', function (bool $preview) {
    AiGenerateAction::fakeEach([rdResponse()]);

    expect(fn () => rdImport()->handleUsing(fn () => null)->withPreview($preview)->queued()->execute())
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->queued() cannot queue a closure handler; use a class implementing ChunkHandler');

    expect(SolarisBatchRun::count())->toBe(0);
    AiGenerateAction::assertNotCalled();
})->with(['run' => false, 'review' => true]);

it('ignores a closure flag on a closure handler: it runs inline', function () {
    Bus::fake();
    AiGenerateAction::fakeEach([rdResponse()]);
    $received = null;

    rdImport()->queued(fn (): bool => true)->runData(['list_id' => 5])
        ->handleUsing(function (array $rows) use (&$received): void {
            $received = $rows;
        })
        ->execute();

    expect($received[0]->runData)->toBe(['list_id' => 5]);
    Bus::assertNothingBatched();
});

it('ignores a closure flag on a closure handler: it stages inline', function () {
    Bus::fake();
    AiGenerateAction::fakeEach([rdResponse()]);

    rdCallOnRow(fn () => rdImport()->handleUsing(fn () => null)->withPreview()->queued(fn (): bool => true), rdList());

    $run = SolarisBatchRun::sole();
    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($run->meta['staging']['mode'] ?? null)->toBeNull();
    Bus::assertNothingBatched();
});

it('queues a closure handler that a configurator restores, when asked with queued()', function (bool $preview) {
    rdUseReviewsPanel();
    AiGenerateAction::fakeEach([rdResponse()]);
    $received = [];
    $handler = function (array $rows) use (&$received): void {
        $received[] = $rows;
    };
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->resultsTo(Handle::bulk($handler));

    rdCallOnRow(
        fn () => rdImport()->handleUsing(fn () => throw new LogicException('Not on the worker.'))
            ->reviewUsing(RecordingStagedRunConfigurator::class)
            ->withPreview($preview)
            ->queued()
            ->runData(['list_id' => 5]),
        rdList(),
    );
    $run = SolarisBatchRun::sole();

    if ($preview) {
        expect($run->status)->toBe(BatchRunStatus::Staged)
            ->and($run->meta['staging']['mode'])->toBe(AiGenerator::STAGING_MODE_QUEUED);
        rdApproveOnPage($run);
    }

    expect($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($received)->toHaveCount(1)
        ->and($received[0][0]->runData)->toBe(['list_id' => 5]);
})->with(['run' => false, 'review' => true]);

it('ignores a closure flag on a closure handler with a configurator, which may only be there for canReview()', function (bool $preview) {
    Bus::fake();
    AiGenerateAction::fakeEach([rdResponse()]);
    $received = new ArrayObject;

    rdCallOnRow(
        fn () => rdImport()->handleUsing(function (array $rows) use ($received): void {
            $received[] = $rows;
        })
            ->reviewUsing(RecordingStagedRunConfigurator::class)
            ->withPreview($preview)
            ->queued(fn (): bool => true),
        rdList(),
    );

    Bus::assertNothingBatched();
    AiGenerateAction::assertCalled();
    expect($received)->toHaveCount($preview ? 0 : 1)
        ->and(SolarisBatchRun::query()->first()?->meta['staging']['mode'] ?? null)->toBeNull();
})->with(['run' => false, 'review' => true]);

it('says a run is processing in the background only while it is', function () {
    AiGenerateAction::fakeEach([rdResponse()]);

    // The sync queue: the run is done, and its completion notification sent, before the request is.
    rdCallOnRow(fn () => rdImport()->handleUsing(RecordingChunkHandler::class)->queued(), rdList())
        ->assertNotNotified((string) filament_solaris_trans('notifications.batch_queued'));

    expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Completed);
});

it('leaves no run behind when a file cannot go to the worker', function (bool $source) {
    Bus::fake();
    $action = AiGenerateAction::make('x')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->prompt('x')
        ->attachments(new LocalImage(__FILE__, 'image/png'))
        ->createRecords()
        ->queued();

    if ($source) {
        $action->sourceRecords([['name' => 'Acme']]);
    }

    expect(fn () => $action->execute())->toThrow(RuntimeException::class, 'not reachable from a worker')
        ->and(SolarisBatchRun::count())->toBe(0);
})->with(['from scratch' => false, 'source rows' => true]);

// ── Rendering ────────────────────────────────────────────────────

it('renders a page whose action would fail when it runs', function (Closure $configure) {
    $list = rdList();
    $make = fn (): AiGenerateAction => $configure(rdImport()->label('Import rows'));

    RunDataGenerateComponent::$makeAction = $make;
    RecordPageGenerateComponent::$makeAction = $make;

    Livewire::test(RunDataGenerateComponent::class)->assertOk()->assertSee('Import rows');
    Livewire::test(RecordPageGenerateComponent::class, ['record' => $list])->assertOk()->assertSee('Import rows');
})->with([
    'throwing closures' => [fn (AiGenerateAction $action) => $action->createRecords()
        ->runData(fn () => throw new LogicException('Not while rendering.'))
        ->fixedAttributes(fn () => throw new LogicException('Not while rendering.'))],
    'fixed attributes with a handler' => [fn (AiGenerateAction $action) => $action->handleUsing(fn () => null)->fixedAttributes(['slug' => 'x'])],
    'a queued closure handler' => [fn (AiGenerateAction $action) => $action->handleUsing(fn () => null)->queued()->withPreview()],
    'no destination' => [fn (AiGenerateAction $action) => $action->runData(['list_id' => 5])],
]);

it('refuses to queue a custom outputSchema() single call, and ignores a closure flag', function () {
    Bus::fake();
    AiGenerateAction::fake(['summary' => 'Good']);
    $received = new ArrayObject;
    $action = fn () => AiGenerateAction::make('summarise')
        ->prompt('Summarise.')
        ->outputSchema(fn (JsonSchemaTypeFactory $schema): array => ['summary' => $schema->string()])
        ->handleUsing(function (array $data) use ($received): void {
            $received[] = $data;
        });

    expect(fn () => $action()->queued()->execute())->toThrow(RuntimeException::class, 'a single-call handler cannot be queued')
        ->and(fn () => $action()->reviewUsing(RecordingStagedRunConfigurator::class)->queued()->execute())->toThrow(RuntimeException::class, 'a single-call handler cannot be queued')
        ->and(fn () => $action()->withPreview()->queued()->execute())->toThrow(RuntimeException::class, 'a single-call handler cannot be queued')
        ->and(fn () => $action()->withPreview()->queued(fn (): bool => true)->execute())->toThrow(InvalidArgumentException::class, 'needs rows to review');
    AiGenerateAction::assertNotCalled();

    $action()->queued(fn (): bool => true)->execute();

    expect($received->getArrayCopy())->toBe([['summary' => 'Good']]);
    Bus::assertNothingBatched();
});
