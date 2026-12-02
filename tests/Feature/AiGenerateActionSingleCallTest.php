<?php

use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingChunkHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

// Spec 57 item 10: a single call (no ->sourceRecords(), no write terminal) runs
// through AiGenerator. forModel() + handler → Rows::generate($count) +
// Handle::bulk(): the handler gets RowResult[]. A custom ->outputSchema() goes
// through the generator's single-response path: the handler gets the raw array.

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingChunkHandler::reset();
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug');
        $table->timestamps();
    });
});

afterEach(function () {
    AiGenerateActionFake::reset();
    RecordingChunkHandler::reset();
    Schema::dropIfExists('seed_categories');
});

function singleCallRecords(): array
{
    return ['records' => [
        ['_index' => 0, 'name' => 'Tech', 'slug' => 'tech'],
        ['_index' => 1, 'name' => 'Science', 'slug' => 'science'],
        ['_index' => 2, 'name' => 'Art', 'slug' => 'art'],
    ], 'failed' => []];
}

function expectSingleCallRows(mixed $rows): void
{
    expect($rows)->toBeArray()->toHaveCount(3)
        ->and($rows)->each->toBeInstanceOf(RowResult::class)
        ->and(array_map(fn (RowResult $row): array => $row->output, $rows))->toBe([
            ['name' => 'Tech', 'slug' => 'tech'],
            ['name' => 'Science', 'slug' => 'science'],
            ['name' => 'Art', 'slug' => 'art'],
        ]);
}

// ── forModel() + handler → RowResult[] ──────────────────────────

it('hands a forModel single-call closure handler RowResult[] under the fake', function () {
    AiGenerateAction::fake(singleCallRecords());

    $received = null;
    $promptUserInput = null;

    AiGenerateAction::make('seed')
        ->prompt(function (array $userInput) use (&$promptUserInput): string {
            $promptUserInput = $userInput;

            return 'Generate categories.';
        })
        ->forModel(SeedCategory::class)
        ->count(3)
        ->handleUsing(function ($data) use (&$received) {
            $received = $data;
        })
        ->execute(['topic' => 'science']);

    expectSingleCallRows($received);
    expect($promptUserInput)->toBe(['topic' => 'science']);   // prompt closure evaluated under the fake
    AiGenerateAction::assertCalledTimes(1);
    AiGenerateAction::assertHandledWith(fn (array $rows) => expectSingleCallRows($rows));
    AiGenerateAction::assertRowsHandled(fn (array $rows) => expect($rows)->toHaveCount(3));
});

it('surfaces a throwing prompt closure under the fake on a forModel single call', function () {
    AiGenerateAction::fake(singleCallRecords());

    $action = AiGenerateAction::make('seed')
        ->prompt(fn () => throw new RuntimeException('prompt boom'))
        ->forModel(SeedCategory::class)
        ->handleUsing(fn ($data) => null);

    expect(fn () => $action->execute())->toThrow(RuntimeException::class, 'prompt boom');
});

it('hands a forModel single-call ChunkHandler class RowResult[] under the fake', function () {
    AiGenerateAction::fake(singleCallRecords());

    AiGenerateAction::make('seed')
        ->prompt('Generate categories.')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->handleUsing(RecordingChunkHandler::class)
        ->execute();

    expect(RecordingChunkHandler::$received)->toHaveCount(1);
    expectSingleCallRows(RecordingChunkHandler::$received[0]);
});

it('hands a forModel single-call closure handler RowResult[] on the real path, asking for count records', function () {
    SolarisAgent::fake([singleCallRecords()]);

    $received = null;

    AiGenerateAction::make('seed')
        ->prompt(fn (array $userInput): string => 'Generate categories about '.$userInput['topic'].'.')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->handleUsing(function ($data) use (&$received) {
            $received = $data;
        })
        ->execute(['topic' => 'science']);

    expectSingleCallRows($received);
    SolarisAgent::assertPrompted(fn ($prompt) => $prompt->contains('Generate categories about science.')
        && $prompt->contains('Generate 3 records.'));
});

it('hands a forModel single-call ChunkHandler class RowResult[] on the real path', function () {
    SolarisAgent::fake([singleCallRecords()]);

    AiGenerateAction::make('seed')
        ->prompt('Generate categories.')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->handleUsing(RecordingChunkHandler::class)
        ->execute();

    expect(RecordingChunkHandler::$received)->toHaveCount(1);
    expectSingleCallRows(RecordingChunkHandler::$received[0]);
});

it('rejects a RowHandler class on a forModel single call', function () {
    AiGenerateAction::fake(singleCallRecords());

    $action = AiGenerateAction::make('seed')
        ->prompt('x')
        ->forModel(SeedCategory::class)
        ->handleUsing(RecordingRowHandler::class);

    expect(fn () => $action->execute())->toThrow(RuntimeException::class, 'ChunkHandler');
});

// ── custom outputSchema() → raw array ───────────────────────────

it('hands a custom-schema single-call handler the raw array under the fake, evaluating the prompt closure', function () {
    AiGenerateAction::fake(['summary' => 'All good']);

    $received = null;
    $promptCalled = false;

    AiGenerateAction::make('summarise')
        ->prompt(function () use (&$promptCalled): string {
            $promptCalled = true;

            return 'Summarise this.';
        })
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])
        ->handleUsing(function (array $data) use (&$received) {
            $received = $data;
        })
        ->execute();

    expect($received)->toBe(['summary' => 'All good'])
        ->and($promptCalled)->toBeTrue();
    AiGenerateAction::assertHandledWith(fn (array $data) => expect($data)->toBe(['summary' => 'All good']));
});

it('hands a custom-schema single-call handler the raw array on the real path', function () {
    SolarisAgent::fake([['summary' => 'All good']]);

    $received = null;

    AiGenerateAction::make('summarise')
        ->prompt(fn (array $userInput): string => 'Summarise '.$userInput['what'].'.')
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])
        ->handleUsing(function (array $data) use (&$received) {
            $received = $data;
        })
        ->execute(['what' => 'the report']);

    expect($received)->toBe(['summary' => 'All good']);
    SolarisAgent::assertPrompted(fn ($prompt) => $prompt->contains('Summarise the report.'));
});

// ── usage events: once per call ─────────────────────────────────

dataset('single call modes', [
    'forModel' => [fn () => AiGenerateAction::make('seed')->prompt('x')->forModel(SeedCategory::class)->count(3)->handleUsing(fn ($data) => null), singleCallRecords()],
    'outputSchema' => [fn () => AiGenerateAction::make('summarise')->prompt('x')->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])->handleUsing(fn (array $data) => null), ['summary' => 'ok']],
]);

it('fires the usage event once per single call under the fake', function (Closure $make, array $response) {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    AiGenerateAction::fake($response);

    $make()->execute();

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertNotDispatched(SolarisResponseFailed::class);
})->with('single call modes');

it('fires the usage event once per single call on the real path', function (Closure $make, array $response) {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    SolarisAgent::fake([$response]);

    $make()->execute();

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertNotDispatched(SolarisResponseFailed::class);
})->with('single call modes');

it('fires the failed event once and skips the handler when a faked single call errors', function (Closure $make, array $response) {
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    AiGenerateAction::fakeError('provider down');

    $make()->execute();

    Event::assertDispatchedTimes(SolarisResponseFailed::class, 1);
    Event::assertNotDispatched(SolarisResponseReceived::class);
    expect(fn () => AiGenerateAction::assertHandledWith(fn () => null))->toThrow(AssertionFailedError::class);
})->with('single call modes');

// ── completion notification (review ruling: kept, like from-scratch createRecords) ──

/** @return array<int, ?string> titles of the notifications sent so far (read the way Notification::assertNotified() does) */
function singleCallNotificationTitles(): array
{
    app(NotificationMailbox::class)->flush();

    $component = new Notifications;
    $component->mount();
    $component->pullNotifications();

    return $component->notifications->map(fn (Notification $notification): ?string => $notification->getTitle())->values()->all();
}

it('sends the batch completion notification once after a forModel single-call handler', function () {
    AiGenerateAction::fake(singleCallRecords());

    AiGenerateAction::make('seed')
        ->prompt('x')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->handleUsing(fn ($data) => null)
        ->execute();

    expect(singleCallNotificationTitles())
        ->toBe([filament_solaris_trans('notifications.batch_completed', ['count' => 3])]);
});

it('titles the single-call completion notification with ->completionMessage()', function () {
    AiGenerateAction::fake(singleCallRecords());

    AiGenerateAction::make('seed')
        ->prompt('x')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->handleUsing(fn ($data) => null)
        ->completionMessage(fn () => 'Seeded!')
        ->execute();

    expect(singleCallNotificationTitles())->toBe(['Seeded!']);
});

it('sends no batch notification on a single call with ->onCompletion([])', function () {
    AiGenerateAction::fake(singleCallRecords());

    $received = null;

    AiGenerateAction::make('seed')
        ->prompt('x')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->handleUsing(function ($data) use (&$received) {
            $received = $data;
        })
        ->onCompletion([])
        ->execute();

    expectSingleCallRows($received);
    expect(singleCallNotificationTitles())->toBe([]);
});

// ── closure-gated ->queued() is ignored on a handler single call ─────
// queued(true) is rejected at configuration for a handler without a source;
// a closure-gated flag resolving true must not reach runQueued(): it runs inline.

it('runs a forModel single-call closure handler inline when queued() is closure-gated', function () {
    Bus::fake();
    Queue::fake();
    SolarisAgent::fake([singleCallRecords()]);

    $received = null;

    AiGenerateAction::make('seed')
        ->prompt('Generate categories.')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->queued(fn () => true)
        ->handleUsing(function ($data) use (&$received) {
            $received = $data;
        })
        ->execute();

    expectSingleCallRows($received);
    Bus::assertNothingDispatched();
    Bus::assertNothingBatched();
    Queue::assertNothingPushed();
});

it('runs a forModel single-call ChunkHandler class inline when queued() is closure-gated', function () {
    Bus::fake();
    Queue::fake();
    SolarisAgent::fake([singleCallRecords()]);

    AiGenerateAction::make('seed')
        ->prompt('Generate categories.')
        ->forModel(SeedCategory::class)
        ->count(3)
        ->queued(fn () => true)
        ->handleUsing(RecordingChunkHandler::class)
        ->execute();

    expect(RecordingChunkHandler::$received)->toHaveCount(1);
    expectSingleCallRows(RecordingChunkHandler::$received[0]);
    Bus::assertNothingDispatched();
    Bus::assertNothingBatched();
    Queue::assertNothingPushed();
});

it('runs a custom-schema single call inline when queued() is closure-gated', function () {
    Bus::fake();
    Queue::fake();
    SolarisAgent::fake([['summary' => 'All good']]);

    $received = null;

    AiGenerateAction::make('summarise')
        ->prompt('Summarise this.')
        ->outputSchema(fn (JsonSchemaTypeFactory $s) => ['summary' => $s->string()])
        ->queued(fn () => true)
        ->handleUsing(function (array $data) use (&$received) {
            $received = $data;
        })
        ->execute();

    expect($received)->toBe(['summary' => 'All good']);
    Bus::assertNothingDispatched();
    Bus::assertNothingBatched();
    Queue::assertNothingPushed();
});
