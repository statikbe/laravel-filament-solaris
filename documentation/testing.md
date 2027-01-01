# Testing

Every Solaris action has a fake that answers its AI calls with a canned response, and `AiGenerator` has one for headless runs. No API call is made while a fake is active.

The fakes sit on laravel/ai's own fakes (`Agent::fake()`, `Image::fake()`, `Transcription::fake()`). Only the provider call is replaced: prompt building, sanitizing, retries, storage, notifications and the `SolarisResponseReceived` / `SolarisResponseFailed` events all run as in production. A faked test sees what a user sees.

| Fake | Answers | Reset trait |
|---|---|---|
| `AiFormAction::fake()` | `AiFormAction` (and subclasses) | `WithAiFormActionFake` |
| `AiGenerateAction::fake()` | `AiGenerateAction` (and subclasses) | `WithAiGenerateActionFake` |
| `ImageGenerationAction::fake()` | `ImageGenerationAction` (and subclasses) | `WithImageGenerationActionFake` |
| `DictationFieldAction::fake()` | `DictationFieldAction` (and subclasses) | `WithDictationFieldActionFake` |
| `DictationToolbarAction::fake()` | `DictationToolbarAction` (and subclasses) | `WithDictationToolbarActionFake` |
| `AiGenerator::fake()` | headless `AiGenerator` runs (jobs, commands, listeners) | `WithAiGeneratorFake` |

## How the fakes route calls

**Each fake answers only its own action.** Every AI call knows which class started it: the action, or `AiGenerator` for a headless run. A fake answers the calls of its class and of its subclasses, so `AiFormAction::fake()` also answers your own `class SummarizeAction extends AiFormAction`. Two faked actions in one test each get their own response, and each fake's assertions see only its own calls.

**Stray-call protection.** While any Solaris fake is active, a call from a class that has no fake fails with `No Solaris fake for <class>`. It never reaches a real provider. The failure goes through the real error handling: an action shows its error notification and dispatches `SolarisResponseFailed` (with that message), a headless `runInline()` throws an `AiException`, and a batch run fails the rows. Because that failure can be swallowed (a notification, a failed row), the test also fails with the same message when the fakes are reset (see [Resetting fakes](#resetting-fakes)). With no Solaris fake active at all there is no protection, so fake every action a test triggers.

A headless `AiGenerator` call (no action) is answered by `AiGenerator::fake()`, not by `AiGenerateAction::fake()`. A generator given an `->eventSource($name, $class)` whose class is a Solaris action counts as that action: its calls go to that action's fake. Any other `eventSource()` class is only an event label, and the calls stay with `AiGenerator::fake()`.

**Don't mix with laravel/ai's fakes.** Don't call `SolarisAgent::fake()`, `ConversationalSolarisAgent::fake()` (or that of their `Strict…` versions, which [strict schemas](configuration.md#strict-schemas--strictschema) use), `Image::fake()` or `Transcription::fake()` in a test that also uses a Solaris fake:

- Faked *before* a Solaris fake, activating the Solaris fake throws a `LogicException` (`SolarisAgent is already faked directly (SolarisAgent::fake()); don't mix that with Solaris fakes. …`).
- Faked *after* a Solaris fake, those calls bypass the Solaris fake. Its failing assertions then say which fake was replaced.

Use the action's `fake()` and `assertPrompted()` instead. laravel/ai's fakes on their own (no Solaris fake in the test) still work.

**Queues.** The fakes live in the test process. They answer inline runs and runs on the `sync` queue. Under `Queue::fake()` the jobs don't run, so assert the dispatch instead. A separately running queue worker is a different process and is never faked (the same as laravel/ai's fakes).

## Resetting fakes

Add the reset trait of each fake a test uses. Each trait resets only its own fake after the test:

```php
use Statikbe\FilamentSolaris\Testing\WithAiFormActionFake;
use Statikbe\FilamentSolaris\Testing\WithImageGenerationActionFake;

uses(WithAiFormActionFake::class, WithImageGenerationActionFake::class);
```

The traits are `WithAiFormActionFake`, `WithAiGenerateActionFake`, `WithImageGenerationActionFake`, `WithDictationFieldActionFake`, `WithDictationToolbarActionFake` and `WithAiGeneratorFake`.

The reset also reports a test-setup mistake noticed during the test, by failing the test: a `fakeEach()` queue that ran out, a prompt-based dictation faked without an AI response, or an AI call from a class without a fake (`No Solaris fake for <class>`). Without the trait such a mistake only shows as a failed call.

The traits use Laravel's `tearDown<TraitName>()` convention, so they run in a test case that extends Laravel's `Illuminate\Foundation\Testing\TestCase` or Testbench's `Orchestra\Testbench\TestCase` (the usual `tests/TestCase.php`, also for Pest tests that `uses()` it), under PHPUnit 11 and 12. They run before the application is torn down.

## AiFormAction

```php
use Statikbe\FilamentSolaris\Actions\AiFormAction;

it('fills the summary field', function () {
    AiFormAction::fake(['summary' => 'A concise summary of the article.']);

    Livewire::test(EditArticle::class, ['record' => $article->getKey()])
        ->fillForm(['title' => 'My Article', 'body' => 'Some text'])
        ->callAction('generateSummary')
        ->assertFormSet(['summary' => 'A concise summary of the article.']);

    AiFormAction::assertCalled();
});
```

The empty-source check runs under the fake too: when every source field is empty the user gets the "Please fill in …" warning and no call is made. Fill a source field in tests that expect a call.

### Per-field metadata

When an action uses `->fieldMetadata()`, the model answers every target field with an envelope, so the fake response must have the same shape. A plain value counts as a failed field.

```php
AiFormAction::fake([
    'summary'  => ['value' => 'A concise summary.', 'evidence' => 'derived'],
    'category' => ['value' => 'tech', 'evidence' => 'verbatim'],
]);
```

The presets use the same envelope: `EvidenceMetadata` expects an `evidence` key (a case value such as `verbatim`), and `ConfidenceMetadata` a numeric `confidence` between 0 and 1 (plus `reasoning` when enabled):

```php
AiFormAction::fake([
    'summary' => ['value' => 'A concise summary.', 'confidence' => 0.9],
]);
```

### Simulating errors

```php
// The call fails with an AiException carrying the message.
AiFormAction::fakeError('Service unavailable');

// The call fails with the timeout text.
AiFormAction::fakeTimeout();

// Partial failure: null values are treated as failed fields.
AiFormAction::fakePartial([
    'summary' => 'This worked',
    'category_id' => null,
]);
```

`fakeError()` and `fakeTimeout()` run the real error path: the user sees the generic error notification (`notifications.error`, "Something went wrong with the AI request. Please try again.") or that of a timeout (`notifications.timeout`), not the message. The message reaches `SolarisResponseFailed` (`$event->exception->getMessage()`) and the logs.

### Assertions

```php
AiFormAction::assertCalled();
AiFormAction::assertCalledTimes(2);
AiFormAction::assertNotCalled();

// The last call: source data, prompt, provider, model, timeout, options, attachments.
AiFormAction::assertCalledWith(function (array $sourceData, string $prompt, $provider, $model, $timeout) {
    expect($sourceData['title'])->toBe('My Article')
        ->and($prompt)->toContain('summary')
        ->and($provider)->toBe('openai')
        ->and($model)->toBe('gpt-4o')
        ->and($timeout)->toBe(120);
});
```

`assertPrompted()` checks laravel/ai's `AgentPrompt` for each of this action's calls (and only this action's calls):

```php
use Laravel\Ai\Prompts\AgentPrompt;

AiFormAction::fake(['summary' => 'A summary.']);

// ... call the action ...

AiFormAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('My Article'));
```

The same static `assertPrompted()` is on every class with a text fake (`AiGenerateAction`, `AiGenerator`, `DictationFieldAction`), and on the fake `fake()` returns. `$fake->prompts()` returns all recorded prompts.

### Preview and conversational refinement

Queue the replies to refinement turns with `fakeRefinement()`. Once the queue is empty, further turns get the action's response.

```php
$fake = AiFormAction::fake(['summary' => 'Initial.'])
    ->fakeRefinement(['_message' => 'Shortened it.', 'summary' => 'Refined.']);

Livewire::test(EditArticle::class, ['record' => $article->getKey()])
    ->fillForm(['title' => 'Test', 'body' => 'Content'])
    ->callAction('generateSummary')
    ->call('solarisRefinePreview', 'Make it shorter');

$fake->assertCalledTimes(1);   // the first call
$fake->assertRefined();
$fake->assertRefinedTimes(1);
$fake->assertRefinedWith(function (string $message, array $attachments) {
    expect($message)->toBe('Make it shorter');
});
```

Refinement turns run the real conversational agent call: they dispatch the usage events, and `assertPrompted()` sees their prompts. `fakeError()` / `fakeTimeout()` fail them too.

Conversations are stored like in production. Without a signed-in user the preview's `conversationId` is `null`. With a signed-in user, laravel/ai stores the conversation, so the test database needs laravel/ai's `agent_conversations` tables (run its migration).

## AiGenerateAction

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

AiGenerateAction::fake([
    'records' => [
        ['name' => 'Technology', 'slug' => 'technology'],
        ['name' => 'Science', 'slug' => 'science'],
    ],
]);
```

The response is what the model returns for that call: the `{records, failed}` envelope for a batched or from-scratch call, the row's own object for a one-call-per-row call, and your schema's object for a single call. `AiGenerateAction::fakeEach([...])` gives one response per AI call, in order. `AiGenerateAction::fakeError('...')` fails every call: the handler doesn't run and the user sees the generic error notification. Queued runs of the action on the `sync` queue are answered by the same fake.

The assertions (`assertCalled()`, `assertCalledTimes()`, `assertNotCalled()`, `assertCalledWithBatch()`, `assertCalledWithUserInput()`, `assertCalledWithAttachments()`, `assertHandledWith()`, `assertRowsHandled()`, `assertPrompted()`) are described in [AiGenerateAction › Testing](ai-generate-action.md#testing).

### Simulating retries

`fakeEach()` accepts a `Throwable` as an entry: it is thrown for that call instead of returning a response. Entries are consumed in order and a retry consumes the next one, so the real retry code runs without a provider:

```php
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\RateLimitedException;

Sleep::fake();

AiGenerateAction::fakeEach([
    new RateLimitedException('Slow down'),            // first call: rate limited
    ['records' => [...], 'failed' => []],             // the retry: succeeds
]);

// ... run an action with ->retries(2)

Sleep::assertSleptTimes(1);
```

Waits use Laravel's `Sleep`, so call `Sleep::fake()` and assert the seconds waited. A non-retryable `Throwable` (such as `InvalidApiKeyException`) fails at once. Every failed attempt dispatches `SolarisResponseFailed` and the successful one `SolarisResponseReceived`, inline and on the `sync` queue alike. `AiGenerator::fakeEach()` works the same way.

When a `fakeEach()` queue runs out, the call fails like a provider error (the row fails, or the error notification is shown), and the test fails when the fake is reset. Use the reset trait.

On a real (non-fake) queued run, the worker looks up the run's user only when a listener for `SolarisResponseReceived` or `SolarisResponseFailed` is registered, to save two queries per job. `Event::fake()` hides listeners, so under `Event::fake()` with no listener registered a worker-dispatched event carries `$event->user === null`. Register a listener before faking (for example `Event::listen(SolarisResponseReceived::class, fn () => null);`), or don't assert on the user.

### Reviewing staged rows

A [`->withPreview()`](ai-generate-action.md#review-before-writing) run makes one AI call per chunk when it stages, and one per chunk of commented rows on every refine turn; approve and discard make none. The same fakes answer both: `AiGenerateAction::fake()` / `fakeEach()` for the action, `AiGenerator::fake()` / `fakeEach()` for a [headless review](ai-generator.md#review-before-writing). A staging call returns the usual `{records, failed}` envelope keyed by `_index` (or the primary key for updates); a refine call returns it keyed by `_row`, the staged row's id:

```php
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;

it('refines a commented row before writing', function () {
    $this->actingAs(User::factory()->create());

    $generator = fn () => AiGenerator::make()
        ->prompt('Describe the categories.')
        ->forModel(Category::class)
        ->inputRows(Rows::from([['name' => 'acme'], ['name' => 'bolt']]))
        ->resultsTo(Create::records());

    AiGenerator::fake(['records' => [
        ['_index' => 0, 'name' => 'Acme', 'description' => 'A company'],
        ['_index' => 1, 'name' => 'Bolt', 'description' => 'Screws'],
    ], 'failed' => []]);

    $run = $generator()->stageInline();
    $acme = $run->stagedRecords()->where('position', 0)->sole();
    $acme->addDraftComment('Shorter');

    AiGenerator::fake(['records' => [['_row' => $acme->id, 'name' => 'Acme', 'description' => 'Firm']], 'failed' => []]);

    $generator()->refine($run, 'Be brief.');

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '## Records')
        && str_contains($prompt->prompt, '"_comment": "Shorter"')
        && str_contains($prompt->prompt, 'Be brief.'));

    $generator()->commit($run);

    expect(Category::pluck('description', 'name')->all())->toBe(['Acme' => 'Firm', 'Bolt' => 'Screws'])
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed);
});
```

- `assertCalledWithRows()` sees the rows a refine turn sent: `_row`, `_input`, the current values, `_reason` (failed rows) and `_comment`.
- A refine with a signed-in user stores its conversation, so the test database needs laravel/ai's `agent_conversations` tables. The staged records table comes with the package migrations.
- Through the action, the overlay's buttons reach the action through a browser event. In a Livewire test, call the review component's actions on `Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])` for row edits, and call the mounted overlay on the page for refine, approve and discard: `->callMountedAction(['reviewRunId' => $run->id, 'reviewOperation' => 'refine', 'reviewMessage' => 'Be brief.'])` (or `'commit'` / `'discard'`; **Apply to all rows** is `'refine_all'` with `'reviewRows' => [$rowId, ...]`).
- When the signed-in user already has a `Staged` run of the action on the page, mounting the action shows the unfinished reviews step (`AiGenerateAction::RESUME_ACTION`) first, so `->callAction()` would press "Start a new run anyway" instead of submitting your form. Mount the action, then `->callMountedAction()` to get past the step, or `->call('mountAction', AiGenerateAction::RESUME_RUN_ACTION, ['runId' => $run->id])` to resume a run. The overlay's close confirmation is `AiGenerateAction::CLOSE_REVIEW_ACTION` (`->callMountedAction()` keeps the review for later; `->call('mountAction', AiGenerateAction::DISCARD_ON_CLOSE_ACTION)` discards it).

**Files.** You don't need to fake the review disk: `AiGenerator::fake()` and `AiGenerateAction::fake()` point it at a fake disk, `solaris-review-testing`. If you call `Storage::fake()` on the configured disk yourself, do it before the Solaris fake; that disk is then used. On a staged run `assertCalledWithAttachments()` gets laravel/ai's `Stored*` files (`StoredImage`, `StoredDocument`, …), not the `Base64*` files you attached. A refine call only carries them when its conversation doesn't have them yet.

### Queued reviews

Run queued staging and the queued approve on the `sync` queue: the staging jobs, the finalizer and the commit jobs then run inside the call, so a test can stage, review and approve in one go. The fakes answer the workers' calls as they answer inline ones: `AiGenerateAction::fake()` / `fakeEach()` for a `->withPreview()->queued()` action (the jobs carry the action's class), `AiGenerator::fake()` / `fakeEach()` for `stageQueued()`.

```php
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;

beforeEach(function () {
    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));  // needs Laravel's job_batches table
});

it('stages an import on the queue and approves it on the review page', function () {
    $this->actingAs($user = User::factory()->create());

    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Acme']], 'failed' => []]]);

    Livewire::test(ImportCompanies::class)->callAction('importCompanies');

    $run = SolarisBatchRun::sole();
    expect($run->status)->toBe(BatchRunStatus::Staged)
        ->and($user->notifications)->toHaveCount(1);  // "Your review is ready"

    Livewire::test(ReviewRun::class, ['run' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'commit', message: null)
        ->assertDispatched(ReviewStagedRun::UPDATED, runId: $run->id, operation: 'commit', ok: true);

    expect(Company::count())->toBe(1)
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Completed);
});
```

- **The review page** is a plugin page: the test's panel needs `FilamentSolarisPlugin::make()->reviews()`, and it must be the current panel (`Filament::setCurrentPanel(...)`). Refine on the page with `operation: 'refine'` and a `message`, as in the overlay. A headless test can call `AiGenerator::fromStagedRun($run)->forUser($user)->commit($run, AiGenerator::stagedRunOptions($run))` instead.
- **While preparing or writing.** To see a `Staging` run or a queued approve in progress, call `Bus::fake()` first: nothing runs, the run stays `Staging` (or `Processing`), and `Bus::assertBatched(fn ($batch) => $batch->jobs->first() instanceof CommitStagedChunkJob)` checks that the approve was dispatched.
- **Configurators** are resolved from the container. Give a test configurator static state (what `configure()` adds, which user ids `canReview()` lets in) and reset it in `beforeEach()`, or bind a test double with `app()->bind(CompanyImportReview::class, ...)`. `assertPrompted()` on a worker's or a refine's prompt shows whether the restored tools arrived.
- **The notification link** comes from `StagedRunReviewUrl`, which is static: reset it in `beforeEach()` with `StagedRunReviewUrl::resolveUsing(null)` when a test registers a resolver.
- **On the `sync` queue a failing job rolls back** inside the batch's transaction: the run still ends `Failed`, but its problems and the failure notification are lost. Test those by running the job and `FinalizeRun` by hand, or on a database queue.

## AiGenerator (headless runs)

Fake a generator that runs outside a Filament action with `AiGenerator::fake()`, `fakeEach()` or `fakeError()`. They take the same responses as the `AiGenerateAction` fakes and answer inline runs and runs on the `sync` queue:

```php
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Testing\WithAiGeneratorFake;

uses(WithAiGeneratorFake::class);

it('summarises a support thread', function () {
    AiGenerator::fake(['summary' => 'All good', 'sentiment' => 'positive']);

    $result = app(SummariseThread::class)->handle($thread);

    expect($result->data['sentiment'])->toBe('positive');
    AiGenerator::assertCalledTimes(1);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('support thread'));
});
```

`AiGenerator::fakeError('...')` makes `runInline()` throw an `AiException` with the message (and fails the rows of a batch run).

The static assertions on `AiGenerator` (also on the fake `fake()` returns):

```php
AiGenerator::assertCalled();
AiGenerator::assertNotCalled();
AiGenerator::assertCalledTimes(2);
AiGenerator::assertCalledWithUserInput(fn (array $input): bool => $input['tone'] === 'dry');
AiGenerator::assertCalledWithAttachments(fn (array $files): bool => count($files) === 1);
// The rows as sent to the AI, each with its identifier (`_index`, or the key for updates).
AiGenerator::assertCalledWithRows(fn (array $rows): bool => count($rows) === 2);
AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('support thread'));
```

`$fake->calls()` lists each call's name, user input, rows, prompt, attachments, provider and model.

## ImageGenerationAction

```php
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\ImagePrompt;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;

it('generates a featured image', function () {
    Storage::fake('public');
    ImageGenerationAction::fake();

    $path = Livewire::test(EditArticle::class, ['record' => $article->getKey()])
        ->callAction('generateImage')
        ->get('data.featured_image');

    Storage::disk('public')->assertExists($path);

    ImageGenerationAction::assertGenerated(fn (ImagePrompt $prompt): bool => str_contains($prompt->prompt, 'product photo')
        && $prompt->size === '3:2');
});
```

The fake answers with a small PNG, and the real code stores it like a generated image: in the action's `->directory()` on its `->disk()`, with a random filename. Read the path from the field rather than expecting a fixed one. A `FileUpload` target gets the PNG as a Livewire temporary upload, and a preview holds the PNG until Accept stores it.

Fake the disk with `Storage::fake()`. If the test didn't, the fake fakes the action's disk itself before the image is stored, so a faked image never reaches a real disk. A disk the test already faked is left as it is, with its files.

```php
ImageGenerationAction::assertCalled();
ImageGenerationAction::assertCalledTimes(1);
ImageGenerationAction::assertNotCalled();

// The last call: prompt, size, quality, provider, model, timeout, disk, directory, attachments.
ImageGenerationAction::assertCalledWith(function (string $prompt, ?string $size, ?string $quality, $provider, ?string $model) {
    expect($prompt)->toContain('product photo')
        ->and($size)->toBe('3:2')
        ->and($quality)->toBe('high')
        ->and($provider)->toBe('openai');
});
```

`assertGenerated()` checks laravel/ai's `ImagePrompt` of every generation the action made, refinement turns included. Refinement turns of the preview are recorded as refinements, not calls: use `assertRefined()`, `assertRefinedTimes()` and `assertRefinedWith(fn (string $message, array $attachments) => ...)` on the fake that `fake()` returns.

## DictationFieldAction

```php
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;

// Transcription only
DictationFieldAction::fake('This is the transcribed text.');

// Transcription, then the action's prompt on the transcript
DictationFieldAction::fake('Meeting notes about deadlines.', aiResponse: [
    'summary' => 'Discussion about project deadlines.',
    'category_id' => 'meetings',
]);

Livewire::test(EditMeeting::class)
    ->callFormComponentAction('body', 'dictateBody')
    ->assertFormSet(['body' => 'This is the transcribed text.']);

DictationFieldAction::assertCalled();
DictationFieldAction::assertTranscribed();
DictationFieldAction::assertTranscribedWith(function (string $transcript) {
    expect($transcript)->toContain('transcribed');
});

// The AI call on the transcript: the same arguments as AiFormAction::assertCalledWith().
DictationFieldAction::assertProcessedWith(function (array $sourceData, string $prompt) {
    expect($sourceData)->toBe(['transcription' => 'Meeting notes about deadlines.']);
});

// Its laravel/ai prompt.
DictationFieldAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('deadlines'));
```

The real dictation path runs: the action reads the recording, sends it to laravel/ai's transcription fake and writes the canned transcript.

- **Recording.** A test has no browser recorder, so while a dictation fake is active the dictation modal starts with a small fake recording. To use your own, mount the action and set the upload field before calling it:

  ```php
  Livewire::test(EditMeeting::class)
      ->mountFormComponentAction('body', 'dictateBody')
      ->set('mountedActions.0.data.'.DictationFieldAction::AUDIO_FIELD, [(string) Str::uuid() => $uploadedFile])
      ->callMountedAction();
  ```

- **Empty transcript.** `fake()` without a transcript (or `fake('')`) gets the real "No speech detected in the recording." warning, and nothing is written.
- **Prompt on the transcript.** When the action sends the transcript through a prompt (`->prompt()` or a preset), pass `$aiResponse`. Without it the call fails, and `WithDictationFieldActionFake` fails the test with a hint to pass one.
- **Own fake.** The AI call on the transcript is answered by the dictation fake itself, never by `AiFormAction::fake()`. Assert it with `assertProcessedWith()`; `AiFormAction`'s assertions don't see it.

## DictationToolbarAction

The RichEditor toolbar's dictation button has its own fake. It works like `DictationFieldAction::fake()` without the AI response: the fake recording, the real transcription path and the empty-transcript warning apply.

```php
use Statikbe\FilamentSolaris\Actions\DictationToolbarAction;

DictationToolbarAction::fake('Dictated text.');

// … trigger the Livewire action …

DictationToolbarAction::assertTranscribed();
DictationToolbarAction::assertTranscribedWith(fn (string $t) => expect($t)->toContain('Dictated'));
DictationToolbarAction::assertCalledTimes(1);
```

## Usage events under the fakes

All fakes dispatch the real `SolarisResponseReceived` / `SolarisResponseFailed` events, so you can test your usage listeners without a provider. The usage comes from laravel/ai's fakes (zero tokens). See [Usage tracking](usage-tracking.md).
