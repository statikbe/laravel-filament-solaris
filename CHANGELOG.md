# Changelog

All notable changes to `laravel-filament-solaris` will be documented in this file.

## v0.7.0 - 2027-01-01

Imports can now belong to something: set a parent's key on every created record, pass private data to your handlers, and queue them without source rows. And when a run fails, the user reads why. **Upgrading from 0.6.x? Read [UPGRADING.md](https://github.com/statikbe/laravel-filament-solaris/blob/main/UPGRADING.md) first.** There is no new migration.

### Before you upgrade

- **Check closure `->queued()` calls on `forModel()` handlers without `->sourceRecords()`.** With a class handler, such a run is now really queued. Before, it silently ran inline.
- **Check tests and published translations of error notifications.** Several titles and texts changed.
- **Finish open reviews of actions that set an AI model** on a page with a record: the action no longer finds them.
- **Subclasses of `AiFormAction`:** `configureAgent()`, `applyGenerationOptions()` and `resolveAiCallParams()` are gone. Override `buildPipelineGenerator()`.

### Added

- **`->fixedAttributes()`:** your own values on every created record, such as a foreign key. The AI isn't asked for them, and they are saved even when not fillable.
- **`->runData()`:** private data for handlers, write hooks and completion handlers. It never reaches the AI.
- **Queued class handlers without source rows** on `AiGenerateAction`, with and without a review.
- **`->fieldLabels()`:** your own words for the fields in the review, instead of headings made from their names.
- **Why a run failed**, below the title of the notification and in `BatchSummary::$failureReason`: a timeout, a rate limit, an incomplete answer, or the reason your app gave with `RowRejected`. In English, Dutch and French, never an exception message.
- **`AiGenerator::continueConversation()`:** the next message in a conversation, without Filament.

### Changed

- Queued runs with failures write one entry to the failure log. Missing credits and a wrong API key are also reported to your error tracker, once per run.
- AI errors Solaris has no text for are noted in the failure log with their class.
- The chat of an `AiFormAction` preview runs through `AiGenerator`, like its first call.
- `AiFormAction::fakeTimeout()` shows the text of a timeout.

### Fixed

- An action with an AI model set (`->provider('anthropic', 'claude-…')`) had no `$record` in its closures.
- `forModel()` read the columns on the default database connection instead of the model's own.

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.6.0...0.7.0

## v0.6.0 - 2026-12-31

A review now shows the photo, PDF or audio the rows were read from, and deletes it when the review closes. **Upgrading from 0.5.x? Read [UPGRADING.md](https://github.com/statikbe/laravel-filament-solaris/blob/main/UPGRADING.md) first.** There is no new migration.

### Before you upgrade

- **Filament 5.12 or newer is required.**
- **Finish open reviews that have files.** Their files are not moved to the new disk, and on MySQL a comment on one can fail.
- **Check the review disk.** Uploads of reviewed runs go to a private disk, `local` by default. With several web servers or workers, set `FILAMENT_SOLARIS_REVIEW_DISK` to one they share. If you published the config, add the `batch_tracking.review.files` block first.
- **Prune abandoned reviews.** They keep their files: set `staged_after_days` or use `--staged-days`.
- **Rebuild your Filament theme.** The review uses new Tailwind classes.

### Security

- **A tampered upload field could make Solaris read any file on the disk** and send it to the AI. Upload fields in an action's `->userInput()` now only accept uploads; a preset path needs `preventFilePathTampering(allowFilePathUsing: …)`. The preview chat and Media Library fields no longer read paths either.
- **`attachmentField()` on your own form** now respects Filament's `preventFilePathTampering()`. Turn it on for those fields: without it, a changed request can still pick another file on that disk. See [Security](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/security.md).

### Added

- **Files in the review:** shown beside the rows and in the row window, on the review page, in the overlay and in the slide-over. Images, PDFs and audio open in place; other types download.
- **One private copy per run.** The run's config, the jobs and the AI conversation only hold its path. The copy is deleted when the review is approved or discarded, when preparing it fails, or when it is pruned. Files from your app's own disks are shown but never deleted.
- **Protected links:** bound to the reviewer, valid for 30 to 60 minutes, and checked against the review's own access rules.
- Settings `batch_tracking.review.files.disk` and `.directory`, and two new icons (`review.files.toggle`, `review.files.download`).

### Changed

- Comments in the review send the files once per conversation instead of on every call. The overlay now sends them too, so the AI corrects with the file in view; this uses more tokens there.
- `--staged-days` also prunes interrupted runs (`Processing` or `Staging`) that have review files. Pruning keeps a run whose files it can't delete, warns, and tries again.
- Uploads in an action's user input (`->storeFiles(false)`) are no longer part of the prompt; send them with `attachmentFromUserInput()`. A stored run keeps an empty array in place of each.
- Tests of staged runs: `assertCalledWithAttachments()` gets `Stored*` files instead of `Base64*`.

### Fixed

- A review of an action with an upload in its own form could not store its settings, and refused even its own user.
- A single `FileUpload` with `->storeFiles(false)` bound with `attachmentFromUserInput()` was silently never sent to the AI.
- `AiFormAction` put an upload's temporary path in the prompt, and failed on several uploads or a multiple select in its user input.
- On MySQL, a comment on a review with a normal photo failed, as the file didn't fit in laravel/ai's conversation table.

See [Review files](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/configuration.md#review-files).

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.5.2...0.6.0

## v0.5.2 - 2026-12-31

### Added

- **Extract records:** `Rows::extract()` and `AiGenerateAction::extract()` read every record in the input (a photo, a PDF, text in the prompt) when only the input knows how many there are. Without it, the prompt asks for a number of new records ("Generate 1 records." by default), and some models stopped there. **If you import from an attachment without `->sourceRecords()`, add `->extract()`.** See [Extract records](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#extract-records).
- `AiGenerator::attachments()` and the per-row `->attachments()` closure accept an `UploadedFile`, Livewire uploads included.
- `BatchSummary::$nothingFound`.

### Changed

- **An unusable answer now fails.** On a run without source rows (`generate()` and `extract()`), an answer without records, or one cut off at the token limit, fails with `AI response error: …`. Before, it was reported as a success with 0 records.
- On such a run, an answer with an empty list shows "No records were found." A staged run then ends `Completed` instead of opening an empty review; if you call `stageInline()` yourself, check the run's status before opening a review.

### Fixed

- A queued run with an empty source (`runQueued()`, `stageQueued()`) never finished and never notified anyone. It now ends `Completed` at once. `stageInline()` with an empty source no longer opens an empty review. Runs that are already stuck stay as they are.
- Uploads whose contents are not recognised use the browser's type, then the extension, instead of being sent as `application/octet-stream`, which providers refuse.
- Docs: laravel/ai's migrations have no publish tag. Use `php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"`.

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.5.1...0.5.2

## v0.5.1 - 2026-12-30

### Fixed

- `shield:generate` (Filament Shield) no longer crashes when review pages are enabled with `->reviews()`: the review page has a general title when no run is loaded.

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.5.0...0.5.1

## v0.5.0 - 2026-12-30

0.5.0 is a large release. **Upgrading from 0.4.x? Read [UPGRADING.md](https://github.com/statikbe/laravel-filament-solaris/blob/main/UPGRADING.md) first**: drain your queues, move to Filament 5 and laravel/ai 1.4.2+, publish and run the new migrations, and rename any customised icon keys.

### Highlights

- **Headless `AiGenerator`**: run AI generation outside actions, inline or queued, with retries, handlers and collected results.
- **Review before writing**: stage generated rows, then edit, refine, exclude and approve them in an overlay or on dedicated review pages.
- **Field metadata**: reasoning, confidence or your own metadata per generated value, with badges and a "Needs attention" tab.
- **Configurable icons**: every icon Solaris draws can be changed through `SolarisIcon` and the `icons` config. `php artisan solaris:icons` lists them. The per-panel icon setters are removed (see UPGRADING).
- **Test fakes on laravel/ai's fakes**: they run through the real code paths.

### Breaking — dependencies

- Requires Filament `^5.0` (was `^4.2||^5.0`); Filament 4 is no longer supported.
- Requires `laravel/ai` `^1.4.2` (was `^0.11`). laravel/ai 1.x renamed the usage token fields: `$event->usage->promptTokens` / `completionTokens` are now `inputTokens` / `outputTokens`, and the cache / reasoning fields live on `TextUsage` (text calls) — update `SolarisResponseReceived` listeners. `SolarisPromptLogger::logUsage()` now logs `input_tokens` / `output_tokens`.

### Breaking — `AiGenerator`

`AiGenerator`'s batch surface moved onto three value objects: `Rows` (what goes in), `Create` / `Update` (where results go) and `Inline` / `Queued` (how it runs). `AiGenerateAction`'s public API is unchanged. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md) and [spec 50](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/50-generator-run-api.md).

`runQueued()` without a write destination and a destination without `forModel()` now throw `InvalidArgumentException` (a `LogicException`) instead of `RuntimeException`; code catching `RuntimeException` around these must adapt. (The closure-sanitizer + queued guard is still a `RuntimeException`.)

| Removed | Replacement |
|---|---|
| `sourceRecords($rows)` | `->inputRows(Rows::from($rows))` |
| `count($n)` | `->inputRows(Rows::generate($n))` |
| `batchSize($n)` | `Rows::from(...)->perCall($n)` |
| `promptContextColumns($cols)` | `Rows::from(...)->context($cols)` |
| `userInput($input)` | `Rows::...->userInput($input)` |
| `createRecords()` | `->resultsTo(Create::records())` |
| `updateRecords()` | `->resultsTo(Update::records())` |
| `trackBatchRuns()` | `->runInline(Inline::make()->track())` (queued runs always track) |
| `onCompletion($h)` | `Inline::make()->onCompletion($h)` / `Queued::make()->onCompletion($h)` |
| `withFailureReport($b)` | `Inline::make()->failureReport($b)` / `Queued::make()->failureReport($b)` |

- `forModel()` together with `->schema()` now throws an `InvalidArgumentException` on batch runs too, not only on single calls.
- `perCall()` and `Rows::generate()` below 1 throw.
- Spec 49's batch-only-setter guard is gone: the setters it guarded no longer exist.
- Inside an `AiGenerator` subclass, a leftover `$this->userInput([...])` in `setUp()` now fails with an undefined-method error instead of being silently ignored.

### Breaking — upgrading and `AiGenerateAction`

See [spec 57](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/57-cleanup.md).

- **Drain your queues before upgrading from 0.4.x.** `ProcessChunkJob` and `BatchRunConfig` no longer restore payloads serialised by an older version (the `__unserialize` upgrade code is gone), so jobs queued before the upgrade fail. Let the workers finish all Solaris jobs first.
  
- Batch run rows must come from `SolarisBatchRun::start()`. It now always writes the `collect_results` and `completionMessage` meta keys (both parameters are required), and `FinalizeRun` / `NotifyOnBatchCompletion` no longer fall back when a meta key is missing: a run row made by hand (for example in your tests) breaks finalization. `BatchRunConfig::$actionClass` is now a required `string`.
  
- `ComponentFactory::toFormValueFromFile()` gained `?string $disk = null, ?string $directory = null, ?string $visibility = null` parameters. Custom factories implementing it must add them to their signature.
  
- `AiGenerateAction` with `->forModel()` + `->handleUsing()` and no `->sourceRecords()` now runs as a from-scratch batch run (`Rows::generate($count)` + `Handle::bulk(...)`):
  
  - The handler receives `RowResult[]` instead of a `BatchResponse` (as `$rows`; `$data` is still injected as an alias of `$rows`). Read each row from `$row->output`.
  - A class handler must implement `ChunkHandler`.
  - The batch completion notification is shown after the run. Turn it off with `->onCompletion([])` or set its title with `->completionMessage()`.
  - A throwing handler marks the rows failed (`handler error: …`, in the summary and the failure report) instead of showing the `handler_error` notification. The exception is `report()`ed once after the handler's tries are used up.
  - The output is sanitized by `->sanitize()` / `->sanitizeField()`; `->retries()`, `->handlerTries()` / `->handlerBackoff()`, `->collectResults()` and `->completionMessage()` apply.
  - `->count()` must resolve to 1 or more. When no rows are generated the handler is not called. The AI's `failed[]` entries go to the summary and the failure report, not to the handler.
  - A custom `->outputSchema()` single call is unchanged: the handler gets the raw, unsanitized array.
  
- `AiGenerateAction` validation now comes from `AiGenerator` for three rules, which throw an `InvalidArgumentException` (a `LogicException`) with the generator's message instead of a `RuntimeException`: `->outputSchema()` together with `->forModel()`, `->createRecords()` / `->updateRecords()` without `->forModel()`, and `->updateRecords()` without `->sourceRecords()`. Code catching `RuntimeException` around these must adapt. The "requires a schema source" rule and the action's other rules stay `RuntimeException`s.
  
- `AiGenerateAction::conversational()` (with `true` or a Closure) throws an `InvalidArgumentException` when the action is configured, instead of failing when it is clicked. (`::withPreview()` was rejected the same way by spec 57; spec 59 lifts that: see Changed.)
  
- The `$row` → `$rows` guard is gone: a `fn ($row)` prompt or `->rowAttachments()` closure on `AiGenerateAction` no longer throws a `LogicException` with a hint, it fails with Filament's `BindingResolutionException` (`[$row] was unresolvable`). Declare `$rows` (or `$source` on `->rowAttachments()`).
  

### Breaking — test fakes

See [spec 58](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/58-fakes-on-laravel-ai.md) and [Testing](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/testing.md).

- Removed the undocumented `AiGenerator` seams `responseGenerator()`, `singleResponseGenerator()` and `rowResponseGenerator()`. Fake a headless run with `AiGenerator::fake()` / `fakeEach()` instead.
- A headless `AiGenerator` run, inline or queued, is no longer answered by `AiGenerateAction::fake()`. Use `AiGenerator::fake()`.
- While any Solaris fake is active, an AI call from an action or generator that has no fake fails with `No Solaris fake for <class>` (through the real error handling: notification, `SolarisResponseFailed`, failed rows), and the test fails with that message when the fakes are reset (the `With…Fake` traits). Fake every action a test triggers.
- An exhausted `fakeEach()` queue no longer throws `AiGenerateActionFakeException` out of the test: the call fails through the real error path (a failed row, the error notification, an `AiException` from `runInline()`), and the test fails when the fake is reset. Use the `With…Fake` trait.
- The `With…Fake` traits reset through Laravel's `tearDown<TraitName>()` convention instead of the `@after` docblock (which PHPUnit 12 ignores, so before this the fakes were never reset and setup mistakes never failed the test). They need a test case extending Laravel's or Testbench's `TestCase` (Pest tests that `uses()` one qualify). The protected `reset…Fake()` methods are renamed to `tearDownWith…Fake()`.
- `SolarisAction::executeAiCall()` gained a last `?AiCallDescriptor $descriptor = null` parameter. Subclasses overriding it must add the parameter and pass it on to `parent::executeAiCall()`; without it the fakes can't record the call's details.
- The protected `AiGenerator::callAgent()` gained a last `array $rows = []` parameter (the enriched rows sent to the AI). Subclasses overriding it must add it and pass it on.
- Mixing laravel/ai's own fakes with Solaris fakes is refused: activating a Solaris fake after `SolarisAgent::fake()`, `ConversationalSolarisAgent::fake()`, `Image::fake()` or `Transcription::fake()` throws a `LogicException`. Faking them after a Solaris fake makes those calls bypass it, and the Solaris assertions say so when they fail.
- Removed the protected `SolarisAction::dispatchResponseReceived()` / `dispatchResponseFailed()` and the `dispatchFake*` helpers. Overrides no longer run: listen to `SolarisResponseReceived` / `SolarisResponseFailed` instead.
- `AiFormAction::fakeError()` and `fakeTimeout()` (and `AiGenerateAction::fakeError()` / `Throwable` entries) now show the real generic error notification (`notifications.error`), not the raw message or the timeout text. The message still reaches `SolarisResponseFailed` and failure reasons. `AiGenerateAction::notifyCallFailure()` no longer shows a raw message for a non-`AiException` cause.
- Under `AiFormAction::fake()` the empty-source-field check runs as in production: an action whose source fields are all empty shows the warning and makes no call. Fill a source field in tests that expect a call.
- Under `AiFormAction::fake()` the preview's `conversationId` is no longer `'fake-conversation-id'`: it is `null` without a signed-in user, and a real stored conversation with one (the test database then needs laravel/ai's `agent_conversations` tables).
- `ImageGenerationAction::fake()` no longer takes a stored path (an argument is ignored) and `ImageGenerationActionFake::getStoredPath()` is removed. The fake's PNG is stored by the real code, with a random filename in the action's directory: read the path from the field. The fake fakes the action's disk when the test didn't; still call `Storage::fake()`.
- `DictationFieldAction::fake($transcript, $aiResponse)` no longer activates `AiFormAction`'s fake: `AiFormAction::assertCalledWith()` / `assertCalled()` don't see the AI call on the transcript any more. Use `DictationFieldAction::assertProcessedWith()`.
- Dictation fakes run the real path: `fake()` / `fake('')` shows the real "No speech detected" warning and writes nothing (it used to write `''`), and a prompt-based `DictationFieldAction` faked without `$aiResponse` fails the test.
- Each `With…Fake` trait resets only its own fake: `WithAiFormActionFake` no longer resets the dictation and image fakes, and `WithDictationFieldActionFake` no longer resets an `AiFormAction` fake. Add the trait of every fake a test uses.
- `AiGenerateActionFake`, `AiFormActionFake`, `ImageGenerationActionFake` and the dictation fakes now extend `Testing\SolarisFake` (`getInstance()` returns `static`); the dictation fakes' `assertCalled` / `assertNotCalled` / `assertCalledTimes` messages use the shared wording.
- Removed protected methods: `AiGenerateAction::enrichBatchWithIdentifier()`, `HasPromptPipeline::runFakeRefinement()`, `HasImageGenerationPipeline::runFakeImagePipeline()` / `writeFakeImageToField()` / `storeFakeImagePreviewData()` / `runFakeImageRefinement()`, and the dictation actions' `processFakeDictation()`. `HasImageGenerationPipeline::generateImage()` gained an optional `?string $refinementMessage` parameter.
- The internal `Support\Batch\AgentCaller` is now `Support\AiCaller`, used by every AI call (actions, generator, worker).

### Removed (breaking for subclasses)

- The protected `HasPromptPipeline::runFakePipeline()` and `HasPromptPipeline::createAgent()` are gone. Calling either through `parent::` is now a fatal error. Overriding either is not an error, but the override never runs. To customise the call, override the protected `buildPipelineGenerator()` (it returns the `AiGenerator` for the run; the form fake is attached after it returns) or configure the `AiGenerator` there.
- Overrides of `configureAgent()`, `applyGenerationOptions()` and `executeAiCall()` no longer affect the first `AiFormAction` / `DictationFieldAction` call. They still apply to `refine()` and to the other actions (`executeAiCall()`: the refinement turn, image generation and transcription). The real path's `SolarisResponseReceived` / `SolarisResponseFailed` events now come from `AiGenerator`. (`dispatchResponseReceived()` / `dispatchResponseFailed()` are removed, see Breaking — test fakes.)

### Added

- Field metadata on the generate side (spec 61, part A): `AiGenerator::fieldMetadata()` / `fieldMetadataInstructions()` and `AiGenerateAction::fieldMetadata()` / `fieldMetadataInstructions()` / `fieldMetadataBadge()`. Every field of a generated row (per-row, batched inside `records[].items`, from scratch, staging and refine) is asked as a `{value, ...metadata}` envelope, the row identifier never; the prompt gets the metadata instructions. Records are unwrapped before reconciliation, sanitizing and writing: handlers get the plain values on `RowResult->output` and the metadata on the new `RowResult->metadata`; `afterWritten()` hooks get it on `WrittenRecord->metadata` (no longer always `[]`). A required field without a value (a malformed envelope, or null) fails the row with `incomplete answer: missing …`. A class metadata travels to queue workers and staged-run rebuilds; a closure one is rejected on `runQueued()` / `stageQueued()` unless a `reviewUsing()` configurator restores it. See [AiGenerator › Field metadata](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#field-metadata) and its "Keep the metadata" recipe.
  
- Field metadata in the review (spec 61, part B): staged rows store their metadata (new `metadata` column on the staged records table; refine replaces it for revised rows; an approve hands it to `afterWritten()` hooks and handlers). The review table shows a badge from the metadata's `badge()` beside each value (reasoning as tooltip), the row modal every metadata key, and a **Needs attention** tab after Ready lists the rows with a field whose metadata `needsAttention()` (new `FieldMetadata::needsAttention()`, default `! startsSelected()`). A run without metadata looks as before. **Migration:** publish the package migrations and run `add_metadata_to_solaris_staged_records_table` (see [Configuration › Staged rows](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/configuration.md#staged-rows)).
  
- `->fieldMetadata()` without an argument means `EvidenceMetadata::make()`, on `AiGenerator`, `AiGenerateAction` and `AiFormAction` (backwards compatible: passing a value, or `null`, works as before).
  
- Editing staged rows by hand (spec 63): the review's row modal opens read-only; **Edit** beside the Proposed heading replaces the proposed values in place with inputs from the run's response schema (text / textarea, numeric, toggle, select for enums incl. `forModel()` backed-enum columns; arrays, objects and undescribed fields read-only) with **Save changes** / **Cancel edit** under them (the row modal loses its footer Cancel; Previous / Next sit on the right); the History section is hidden when a row has none. A save is validated against the schema, sanitized with the run's sanitizers, stores only the changed fields, drops their metadata (an *Edited* badge replaces the metadata badge, so fixed rows leave Needs attention) and adds a history entry (who, when, old → new per field). A failed row whose edit completes its required values becomes Ready ("fixed by hand"). Refine turns list hand-edited fields as `_edited` with an instruction to keep them and ignore the AI's values for them. Review page and overlay alike, for whoever may review the run while it is Staged. **Migration:** publish the package migrations and run `add_edited_fields_to_solaris_staged_records_table` (see [Configuration › Staged rows](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/configuration.md#staged-rows)). See [AiGenerateAction › Editing rows by hand](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generate-action.md#editing-rows-by-hand).
  
- Applying guidance to all rows of the review (spec 64): **Apply to all rows**, next to Submit review, sends the general message to every non-excluded row the review table shows (its tab and search), named on the button ("Apply to 6 rows on Failed"), after a confirmation with the number of rows and AI calls. A normal inline refine turn in which the message is each row's comment (after its draft, if any) and is not sent again as `## Reviewer message`; hand-edited fields stay locked; each sent row's history entry is marked `scope: all` ("Sent to all rows" in the row modal). Headless: `AiGenerator::refineAll($run, $rowIds, $message, $options)`; the review relays it to its host as the new `ReviewOperation::RefineAll` (`refine_all`) with the row ids (`ReviewStagedRun::REQUESTED` gained a `rows` param; `HostsStagedReview::handleStagedReviewRequest()` and `ReviewOperation::handle()` / `perform()` a `$rows` argument), which the generator re-checks against the run. See [AiGenerateAction › Applying guidance to all rows](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generate-action.md#applying-guidance-to-all-rows).
  
- Row rejections (spec 62): throw `RowRejected::because('…')` (or any exception implementing the new `Contracts\RejectsRow`) from a `Handle` handler, or while a `Create` / `Update` write saves the record (a model observer), to fail the row with that reason as written: no `handler error:` / `write error:` prefix, not `is_error` (the review and problems table show it to every reviewer), never retried, never `report()`ed. A `Handle::bulk()` handler rejects its whole chunk. Inline, queued and on review approve. From `afterWritten()` / `afterChunkWritten()` it stays a hook error. See [AiGenerator › Rejecting a row](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#rejecting-a-row).
  
- Review configurators: `AiGenerator::reviewUsing()` / `AiGenerateAction::reviewUsing()` take a class implementing the new `StagedRunConfigurator` contract. Its `configure(AiGenerator, SolarisBatchRun)` restores what a run's stored config cannot carry (closure prompt over the rows, closure handlers, hooks, `retryWhen` and sanitizers, tools, local attachments) when the queue or the review page rebuilds the generator; its `canReview(Authenticatable, SolarisBatchRun)` decides who may review the run, including runs without a user. A rebuild that does not restore what the original had, or that changes the destination type, is refused. See [AiGenerator › Configurators](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#configurators-reviewusing) and [spec 60](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/60-review-page-and-queued-staging.md).
  
- Rebuilding a staged run: `AiGenerator::fromStagedRun($run)` and `AiGenerator::stagedRunOptions($run)`, from a generator config stored encrypted on the run at staging (`meta.review`).
  
- Queued staging: `AiGenerator::stageQueued(?Queued)` stages a run on the queue (new `BatchRunStatus::Staging`), then `Staged` with a "ready for review" database notification linking to the review page, or `Failed` with a failure notification and report. A queued-staged run is approved on the queue: `commit()` dispatches `CommitStagedChunkJob`s and returns the run. The completion notification goes to the run's user and to the user who approved it (`meta.staging.approved_by`; once when they are the same, the approver alone on a run without a user); only the run's user gets the failure-report download links. See [AiGenerator › Queued staging and approve](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#queued-staging-and-approve).
  
- Queued previews: `AiGenerateAction::withPreview()` combined with `->queued()` stages on the queue with a "preparing your review" message; the review happens on the review page. The unfinished-reviews step also lists runs being prepared or written, and Resume opens the review page when it can rebuild the run and the signed-in user may open it (the panel's `visible()` gate included); otherwise the overlay. A run whose configurator throws is reported and left out of the step and the Reviews index. See [AiGenerateAction › Queued previews](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generate-action.md#queued-previews).
  
- Review pages: `FilamentSolarisPlugin::reviews()` registers a Reviews index (the runs you may review, also preparing and writing ones) and a review page per run, with `reviewsNavigationGroup()`, `reviewsNavigationLabel()`, `reviewsNavigationIcon()`, `reviewsNavigationSort()` and `reviewsNavigationVisible()`. Off by default. Runs are bound to the Filament tenant they were staged in. `StagedRunReviewUrl::resolveUsing()` sets the link of the ready notification; `resolveUsing(null)` goes back to the plugin's review page (a resolver that returns `null` sends no link). Failure reasons built from a caught exception (write, AI call, attachments, job and hook errors) are flagged `is_error` on `solaris_batch_problems` and `solaris_staged_records`; the review screens (problems list, status tooltip, row modal) show them as a generic message unless `app.debug` is on, and AI failure reasons as written. The review page offers the CSV / XLSX failure report (which keeps every reason) to the run's user only. **Publish and run the new `add_is_error_to_solaris_batch_problems_table` migration** (a no-op on a fresh install). See [Configuration › Review pages](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/configuration.md#review-pages).
  
- `batch_tracking.review.notify` (default `true`) switches the queued-staging notifications, independent of `batch_tracking.completion.notify`.
  
- Tools on queued runs: with a `->reviewUsing()` configurator, `runQueued()` (and `AiGenerateAction::queued()`) rebuild the generator on every job, so the configurator's tools reach the worker and closure handlers, sanitizers, write hooks and `retryWhen` are accepted. Without a configurator tools are still dropped and closures rejected. See [AiGenerator › Run queued](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#run-queued).
  
- `SolarisBatchRun::canReview()`, `belongsToCurrentTenant()` and `StagedRunException::otherTenant()`.
  
- Review before writing: `AiGenerateAction::withPreview()` stages the generated rows instead of writing them and opens a review overlay (full-screen, or a slide-over with `->previewSlideOver()`). The reviewer comments on rows (one by one or in bulk), excludes or includes them, and submits the comments as a refine turn in the run's laravel/ai conversation; the AI revises only the commented rows. **Approve & write** sends the reviewed rows through the action's real destination inline, with the usual summary, notification, collected results and failure report; **Discard** writes nothing. Only the user who staged the run can review it, unless a configurator says otherwise (see above). Not on the single-call path (rejected when the action runs). See [AiGenerateAction › Review before writing](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generate-action.md#review-before-writing) and [spec 59](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/59-review-generated-rows.md).
  
- Unfinished reviews: closing the review overlay while the run is still in review asks first ("This review isn't finished", with its ready / failed rows and unsent draft comments): **Keep for later**, **Discard review** or **Back to review**. Clicking a `->withPreview()` action when you have unfinished reviews of that action on that page first lists them (newest five, "+N more"), each with **Resume** (reopens its overlay) and **Discard**, plus **Start a new run anyway**. See [Closing the overlay](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generate-action.md#closing-the-overlay) and [Resuming an unfinished review](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generate-action.md#resuming-an-unfinished-review).
  
- Headless review API on `AiGenerator`: `stageInline(?Inline)`, `refine($run, ?string $message, ?Inline)`, `commit($run, ?Inline): BatchSummary|SolarisBatchRun` and `discard($run)`, with `StagedRunException` (not staged, not the owner, not reviewable, nothing to refine; translated messages). New `BatchRunStatus::Staged` / `Discarded`, `SolarisBatchRun::stagedRecords()` / `ensureActingUser()` / `ensureReviewer()`, the `SolarisStagedRecord` model (`addDraftComment()`, `clearDraftComment()`, `exclude()`, `include()`) with `StagedRecordStatus`, and the `ReviewStagedRun` Livewire component with the `HostsStagedReview` trait and `ReviewOperation` to host it on your own page. See [AiGenerator › Review before writing](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#review-before-writing).
  
- Staged rows live in the new `solaris_staged_records` table (`batch_tracking.database.tables.staged_records`), and runs gain a `conversation_id` column. **Publish and run the two new package migrations**, `add_conversation_id_to_solaris_batch_runs_table` and `create_solaris_staged_records_table`. Refine turns also need laravel/ai's conversation tables. See [Configuration › Staged rows](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/configuration.md#staged-rows).
  
- `solaris:prune-batches --staged-days=N` and `batch_tracking.database.pruning.staged_after_days` (default `null`) prune abandoned `Staged` runs by last activity; `Discarded` runs are pruned with `--days`, like `Completed` and `Failed` runs.
  
- Fakes on laravel/ai's fakes: the Solaris fakes now replace only the provider call, so prompt building, retries, sanitizing, storage, notifications and the usage events run as in production. New: `AiGenerator::fake()` / `fakeEach()` / `fakeError()` for headless runs (inline and the `sync` queue); `assertPrompted(Closure(AgentPrompt))` on every text fake, scoped to that fake's own calls, and as a static call on `AiFormAction`, `AiGenerateAction`, `DictationFieldAction` and `AiGenerator`; static `AiGenerator::assertCalled()` / `assertNotCalled()` / `assertCalledTimes()` / `assertCalledWithUserInput()` / `assertCalledWithAttachments()` / `assertCalledWithRows()`; `ImageGenerationAction::assertGenerated(Closure(ImagePrompt))` and `ImageGenerationActionFake::imagePrompts()`; `DictationFieldAction::assertProcessedWith()` for the AI call on the transcript; the `WithImageGenerationActionFake` and `WithAiGeneratorFake` reset traits. Stray-call protection: while any Solaris fake is active, an AI call from an action (or generator) without a fake fails with `No Solaris fake for <class>` instead of reaching a provider, and fails the test when the fakes are reset. See [Testing](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/testing.md) and [spec 58](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/58-fakes-on-laravel-ai.md).
  
- Collected results and a custom completion message: `->collectResults()` on `Create` / `Update` / `Handle` (and `AiGenerateAction`) stores one result per accepted row in the new `solaris_batch_results` table, with a morph `subject` for the written or returned model and a JSON `value` otherwise. `BatchSummary::$results` / `$resultsTruncated` carry the first `batch_tracking.results.summary_limit` (default 100) results, `CollectedResult` covers untracked inline runs, and `SolarisBatchRun::results()` reads them all. `->completionMessage()` on `Inline` / `Queued` / `AiGenerateAction` (a `CompletionMessage` class, or a Closure inline) sets the completion notification title (`BatchSummary::$message`). Off by default. The new `create_solaris_batch_results_table` migration is one of the package migrations: publish and run it with the others. New config `batch_tracking.database.tables.results` and `batch_tracking.results.summary_limit`. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#collected-results-collectresults) and [spec 56](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/56-collected-results-and-completion-message.md).
  
- Retries: `Inline` / `Queued` `->retries(times, backoff)` retry a failed AI call in place (the same rule as laravel/ai: rate limited, overloaded and connection errors; waits honour the provider's `Retry-After`), `Handle::using(...)->tries()->backoff()->retryWhen()` retries a failing handler with the same `RowResult` key, and the action gets `->retries()`, `->handlerTries()` and `->handlerBackoff()`. New `NotRetryable` and `RetryDecider` contracts, `batch_tracking.retries.max_wait` config (default 60 seconds), and `AiGenerateActionFake::fakeEach()` accepts `Throwable` entries. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#retries) and [spec 55](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/55-retries.md).
  
- Queue plumbing: `queue()`, `connection()` and `throttle(perMinute, key: 'solaris')` on `Queued`, `queue()` / `queueConnection()` / `throttle()` on `AiGenerateAction`, `queue()` / `queueConnection()` on `FilamentSolarisPlugin`, and `batch_tracking.queue.{name,connection,throttle_window}` config. Throttling is a shared rate limit per key. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#queue-connection-and-throttle) and [spec 54](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/54-queue-plumbing.md).
  
- One call per row: `Rows::from(...)->onePerCall()` with per-row `->attachments(fn ($row) => ...)` on `AiGenerator`, and `->onePerCall()` / `->rowAttachments()` on `AiGenerateAction`. Each row gets its own AI call and its own files, with every destination (`Create`, `Update`, `Handle`), inline or queued (one job per row; a per-row file problem fails only that row). See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#one-call-per-row-onepercall) and [spec 53](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/53-one-call-per-row.md).
  
- `AiGenerateAction::handleUsing()` now accepts `string|Closure` (a `RowHandler` class for per-row runs), and the protected `$handler` property type is widened to match. Subclasses overriding either with the old `Closure` types must update their signatures.
  
- `Handle::using()` / `Handle::bulk()` destinations for `AiGenerator::resultsTo()`, and per-row `->handleUsing()` / `->handleChunkUsing()` on `AiGenerateAction` (with `->sourceRecords()`): hand generated rows to your own code, inline or queued (class handlers). Handlers receive a `RowResult` (output, source, run-wide index, idempotency key, run id, user input); a throwing handler fails the row, not the run. A custom `->schema()` now works in batched mode. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#send-results-to-your-code-handleusing--handlebulk) and [spec 52](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/52-handle-destinations.md).
  
- `afterWritten()` (per row) and `afterChunkWritten()` (per AI call) hooks on `Create` / `Update` and `AiGenerateAction`, inline and queued. They receive `WrittenRecord`s (identifier, model, input, metadata); hook errors never fail the row and surface as `hook_error` rows in the failure report, in `BatchSummary::$hookErrors` and as a report link on the completion notification. Class hooks (`AfterWritten` / `AfterChunkWritten`) are required for queued runs. `BatchProcessor` now collects per-row results through a `RowTerminal`. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#act-on-what-was-written-afterwritten--afterchunkwritten) and [spec 51](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/51-per-row-collection-and-after-written.md).
  
- `AiFormAction::withSelectablePreview()`: let the user tick which generated fields the preview writes, optionally limited to a field subset. Implies the preview. See [AiFormAction › Selectable fields](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-form-action.md#selectable-fields).
  
- `AiFormAction::fieldMetadata()`: ask the model for metadata (evidence, reasoning, …) beside each target field's value. Shown in the preview modal; reusable as `FieldMetadata` subclasses; `fieldMetadataInstructions()` explains the keys to the model. See [AiFormAction › Per-field Metadata](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-form-action.md#per-field-metadata).
  
- `EvidenceMetadata` and `ConfidenceMetadata` presets with shipped `Evidence` / `ConfidenceLevel` enums (or your own via `MetadataVocabulary` / `ConfidenceBand`), colored badges beside field labels in the preview (`FieldMetadata::badge()`, `fieldMetadataBadge()`), and a selectable preview that starts ticked from metadata (`startsSelected()`). `fieldMetadata()` and `fieldMetadataInstructions()` accept closures. See [AiFormAction › Evidence and confidence presets](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-form-action.md#evidence-and-confidence-presets).
  
- `AiFormAction::annotateFields()`: show each field's metadata as a form hint after a direct write or preview Accept, merged with the field's own hint, also inside repeaters and builders. Shown until the field is edited, never persisted. See [AiFormAction › Field annotations](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-form-action.md#field-annotations).
  
- `AiFormAction::afterFieldsWritten()`: a callback with the written `$values` and their `$metadata`, on the direct path and on preview Accept.
  
- Reusable `AiGenerator` subclasses: override the new `setUp()` hook to configure a generator once and use it from any call site. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md).
  
- `AiFormAction` (and `DictationFieldAction`) now run their first AI call through `AiGenerator`; the form fake runs through the same path. Real-path behaviour of actions without subclass overrides is unchanged (see Removed below). Under `AiFormAction::fake()`, `tools()` closures are now evaluated and prompt logging runs, like on the real path. See [spec 48](https://github.com/statikbe/laravel-filament-solaris/blob/main/specs/48-aiformaction-routing.md).
  
- `AiGenerator::forModel()` (with `only()`, `except()`, `columnHints()`, `columnEnums()`) and `sanitize()` / `sanitizeField()` now apply to single calls too, not only batch runs. `$result->data` is sanitized; `$result->response` stays raw. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#schemas-from-a-model-and-sanitizers).
  
- `AiGenerator::conversational()`: single calls can return a `_message` beside the data. Rejected on batch runs with an `InvalidArgumentException`. See [AiGenerator](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md).
  
- Single `AiGenerator` calls now log the prompt, agent schema and response through `SolarisPromptLogger` when prompt logging is enabled.
  
- `AiGenerator` headless generation service (`Statikbe\FilamentSolaris\Generation\AiGenerator`)
  for single structured AI calls outside a Filament action (jobs, listeners,
  commands, chaining). Returns a `GenerationResult`; throws `AiException` on
  failure. `AiGenerateAction`'s single-call path now delegates to it.
  
- `AiGenerateAction::queued()` — run the records loop on the queue (`Bus::batch` of per-chunk jobs) instead of inline, for imports/enrichment beyond \~50 rows. Pre-renders each chunk's prompt in-request, dispatches `ProcessChunkJob`s that reconcile + write on the worker, and finalizes via `FinalizeRun` (fires `SolarisBatchCompleted`). Requires `->forModel()` + `->createRecords()`/`->updateRecords()`; handler-mode and custom `->outputSchema()` stay inline-only. Queued mode always persists a `SolarisBatchRun`. Jobs run with `tries = 1` (`createRecords` is not idempotent; `updateRecords` is retry-safe). See `documentation/ai-generate-action.md` → "Large imports — `->queued()`".
  
- Queued single-call imports: `->queued()` with **no `->sourceRecords()`** dispatches one job that generates from scratch (e.g. extract a product list from an attached PDF). Attachments are first-class on the queue — resolved in-request and serialized into the jobs; they must be disk-backed/base64/remote (a local filesystem path is rejected at dispatch).
  
- `SolarisBatchProgressed` event (per-chunk progress substrate). Both `SolarisBatch*` progress/completed events are now broadcast-ready on a public `solaris.batch.{runId}` channel (counts only), gated by `batch_tracking.live_updates.broadcast` (`null` = auto when a broadcaster is configured).
  
- `AiGenerateAction::liveBatchUpdates()` — with `->queued()`, the action button disables + shows a progress tooltip + self-`wire:poll`s while the user's run is in flight, re-enabling on completion (poll interval `batch_tracking.live_updates.poll_interval`, default `3s`). Polling by default; apps with Echo can consume the broadcast events for a poll-free UI.
  
- `AiGenerateAction::onCompletion()` — a unified `BatchCompletionHandler` strategy invoked when a records-loop run finishes, **inline or queued identically**. Accepts one class or an ordered list; resolves per-action → config `batch_tracking.completion.handlers` → framework default `[NotifyOnBatchCompletion]`. Handlers receive a serializable `BatchSummary` (counts/status; failure detail via `solaris_batch_problems` by `runId`). The default `NotifyOnBatchCompletion` flashes a toast inline and sends a Filament database notification to the run's user when queued (config `batch_tracking.completion.notify`). Closes the queued completion-notification gap and the job-level-failure run-status gap (a batch with failed jobs now finalizes as `Failed`).
  
- `solaris:prune-batches {--days=} {--force}` command — deletes old terminal batch runs (problems cascade) to keep the tracking tables tidy. Retention is opt-in (`--days` or `batch_tracking.database.pruning.after_days`, default `null`); deletes only `Completed`/`Failed`/`Discarded` runs finished before the cutoff, in chunks (`batch_tracking.database.pruning.chunk`). Schedule it yourself. `solaris_batch_problems.batch_run_id` gained a cascading foreign key.
  
- Failure report download — a tracked/queued run that finishes with failures surfaces "Download failures (CSV/XLSX)" actions in its completion notification. The file is generated on click from `solaris_batch_problems` (openspout, no stored files) via a signed download route (`filament-solaris.batch-failures.download`). Toggle globally with `batch_tracking.completion.failure_report` (default `true`) or per action with `->withFailureReport()` (per-action overrides config). Tracked/queued completions now also persist to the database notification (the bell) so the download links stay accessible; inline runs additionally flash a toast.
  

### Changed

- Review page: the problems of a completed or failed run are a table (#, input, kind, reason) with search, pagination, kind tabs and a row modal with the full reason and input, instead of the first 50 as a list; the failure report downloads move into its header. `#` matches the review table's row number (identifier + 1); an `Update` run shows record keys. Runs now record `meta.staging.identified_by` (`position` or `key`); runs staged before show the raw identifier.
- Review table: tabs (All, Ready, Failed, Commented, Excluded) with an icon and the run's count replace the count badges and the State filter; previous / next in the row modal follow the active tab.
- Rows without any prompt context column (spec 62): with `->context([...])` / `->promptContextColumns([...])`, a row that has none of the columns is no longer sent to the AI with only its identifier; it fails before the call with `none of the prompt context columns (…) are in this row` (not `is_error`). Rows with at least one column are sent as before; an AI call whose rows all fail this way is not made. Batched, one-call-per-row, queued and staged runs. See [AiGenerator › Rows without any context column](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/ai-generator.md#rows-without-any-context-column).
- `->withPreview()`: a fresh inline run now opens on the review page when it can host the run (the same conditions as Resume: rebuildable run, a review page URL on a panel the user may open), instead of always in the overlay. The overlay remains the fallback.
- Review row modal: **Previous** / **Next** step through the rows in the table's order (filter, search, sort, across pages), with "Row N · i of n" in the heading; a typed comment is kept as the row's draft when moving on. Exclude / include in the modal move on to the next row instead of closing it.
- `AiGenerateAction::withPreview()` is no longer rejected: it turns on the review before writing (see Added). It throws an `InvalidArgumentException` when the action runs on the single-call path (a custom `->outputSchema()` without `->sourceRecords()`), or combined with `->queued()` when the run cannot be rebuilt from its stored config (closures or tools without `->reviewUsing()`), and a `RuntimeException` without an application key. `->conversational()` stays rejected.
- `SolarisStagedRecord::exclude()` / `include()` (and the review table's bulk updates) only change rows while their run is `Staged`, in one conditional update, so an approve's rows cannot change after it claimed the run.
- `CommitStagedChunkJob` (the queued approve) runs once with a 60-second timeout; keep the queue connection's `retry_after` above it.
- `solaris:prune-batches --days` now also prunes `Discarded` runs, and the command adds `--staged-days`.
- A tracked inline from-scratch run (`Inline::make()->track()` with `Create` and `Rows::generate()`) now persists its counts and problem rows, as tracked source-row runs already did. Before, the run row was created and completed, but its counts and problem rows were not persisted.

### Fixed

- Docs: [Configuration › Staged rows](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/configuration.md#staged-rows) explains upgrading laravel/ai conversation tables published under 0.x (`Unknown column 'participant_type'` on the first Submit review).
- The full-screen review overlay scrolls: Filament gives a full-screen (`Width::Screen`) modal no overflow of its own, so rows below the fold and the review's buttons were out of reach.
- A review (`->withPreview()`, `stageInline()`, `stageQueued()`) whose every row failed with an error — the AI provider refused every call, e.g. out of credits — is no longer staged as a table of failed rows with nothing to do: the run ends `Failed`, inline with the AI error notification (`stageInline()` throws a `BatchGenerationException`), on the queue with the "Preparing the review failed" notification and failure report. Rows the AI itself failed are still staged. New `SolarisBatchRun::stagedRunError()`.
- The review shows a callout above the table when rows failed with an error: their count and the first error, as recorded to the user who started the run and generically to other reviewers (unless `app.debug` is on). New `SolarisBatchRun::stagedErrorSummary()`.
- A refinement turn with a signed-in user and no stored conversation starts one and keeps it for the next turns (`continueOrStart`, writing the new conversation id back to the preview); before, it was a `TypeError`.
- A queued job that fails as a whole (retry window exceeded, crash on its last attempt) now records its rows as failed (`job failed: <message>`) instead of leaving them uncounted.
- A throwing `SolarisBatchProgressed` listener no longer fails a job that already finished.
- A batched AI response whose `records` or `failed` is not a list of objects (e.g. `"records": "…"`, or a string or JSON list as an entry) now fails that chunk's rows with `AI response error: expected … got …`, like any unusable AI response, and is not retried. Before, it was a `TypeError` that crashed the queued job (or the inline run).
- Compatible with Filament 5.12: `InteractsWithSolarisPreview::unmountAction()` matches the new `bool|string|null $cancelParentActions = null` signature (before, loading a component that uses it was a fatal error on 5.12) and forwards the argument as given, so each Filament version keeps its own default. The `$set` lookup uses `skipComponentsChildSchemasWhileSearching()` where available (renamed in 5.12).
- Preview Accept writes only the action's target fields. The preview data round-trips through the browser, so before this a tampered request could set any form field.
- The preview state (`solarisPreviewData`) is now `#[Locked]`: the browser can no longer change the values, labels, metadata or image paths that Accept writes. The field selection moved to its own client-editable property, `solarisPreviewSelected`.
- `AiGenerator` falls back to the configured `ai.default_provider`, `ai.default_model` and `ai.default_timeout` when none is set, like the actions do. Headless callers (jobs, listeners) no longer hit the laravel/ai default provider.
- `ImageGenerationAction` honours `->disk()`, `->directory()` and `->visibility()` when it stores a generated image, on a direct write and on preview Accept (before, only the testing fake read them; the real path always used the `image_generation.default_*` config). They are ignored for `FileUpload` / `SpatieMediaLibraryFileUpload` targets, which use the component's own storage. `ComponentFactory::toFormValueFromFile()` gained optional `$disk`, `$directory` and `$visibility` parameters; custom factories implementing it must add them to their signature (see Breaking).
- A refinement turn on `AiFormAction` (`refine()`) now applies the action's `->tools()`, like the first call. Before, follow-up turns ran without tools.
- `SolarisAgent` no longer overrides laravel/ai's `Promptable::withTools()`: per-call tools go through laravel/ai's own runtime-tools mechanism. `SolarisAgent::tools()` returns `[]`.
- `SolarisResponseReceived` reports the provider and model that actually answered (from the response's `meta`), so after a failover it names the fallback provider instead of the requested provider list. It also carries laravel/ai's `invocationId` (new trailing constructor argument, `null` for image and transcription calls). `SolarisResponseFailed` keeps the requested values, since there is no response. See [Usage tracking](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/usage-tracking.md).
- The package's own test suite runs with `vendor/bin/pest --parallel`: each worker compiles views into its own directory.

### Changed — test fakes

- A `SolarisResponseReceived` / `SolarisResponseFailed` listener (or the usage logger) that throws on an action's call is now `report()`ed and swallowed, as on the generator and worker paths; before, it bubbled out of the action.
- Under the fakes, refinement turns, image generation and dictation dispatch the real `SolarisResponse*` events (with laravel/ai's zero-token usage), the worker dispatches them on the `sync` queue too, and text calls carry an `invocationId`. Refinement and image refinement prompts are visible to `assertPrompted()` / `assertGenerated()`.
- An image preview under the fake holds a real PNG (was the literal `'fake'`); `ImageGenerationAction::assertCalledWith()`'s attachments are the image attachments actually sent.
- `FileUploadFactory` stores through Livewire's `FileUploadConfiguration::storage()` (same disk in production; in tests Livewire fakes its temporary disk as for a real upload).

### Removed

- The `locale.default` config key, `FilamentSolarisConfig::getDefaultLocale()` and `FilamentSolarisPlugin::defaultLocale()`. The key was never read: prompts use the action's `->locale()` or `app()->getLocale()`.
- `AiFormActionFake::forAction()`.
- `AiGenerateActionFake::getResponse()` (use `nextResponse()`).

### Changed (behaviour, headless callers)

- Queued runs now dispatch `SolarisResponseReceived` / `SolarisResponseFailed` from the worker too (action name and class from the run config, user from the run row, `livewireComponent` null). Listeners that assumed a silent worker will now see these events. See [Usage tracking](https://github.com/statikbe/laravel-filament-solaris/blob/main/documentation/usage-tracking.md).
- A single `AiGenerator` call now honours `forModel()` and `sanitize()` (both were silently ignored before). `forModel()` combined with `->schema()` throws an `InvalidArgumentException` on every mode.
- A `Handle::using()` / `Handle::bulk()` handler that still fails after its tries is now `report()`ed: once per failed call (once per chunk for `Handle::bulk()`), inline and queued, including the `AiGenerateAction` handlers. A retry that succeeds reports nothing. The row still fails with `handler error: …` and the counts are unchanged. `Create` / `Update` write failures are still not reported.

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.4.1...0.5.0

## v0.4.1 - 2026-09-15

- Add default ai provider, model and timeout to AiGenerator.

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.4.0...0.4.1

## v0.4.0 - 2026-09-14

### What's Changed

* major refactor the package to support async processing, ai actions beyond forms, etc. This is work in progress.
* chore(deps): update laravel/ai requirement from ^0.7 to ^0.8 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/12
* chore(deps): update laravel/ai requirement from ^0.8 to ^0.9 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/14
* chore(deps): bump actions/checkout from 6 to 7 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/13
* chore(deps): bump actions/setup-node from 6 to 7 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/15
* chore(deps): update laravel/ai requirement from ^0.9 to ^0.10 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/16
* chore(deps): update laravel/ai requirement from ^0.10 to ^0.11 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/17

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.3.0...0.4.0

## 0.3.0 - 2026-05-28

### What's Changed

* Fix openrouter voice transcription by @kristofser in https://github.com/statikbe/laravel-filament-solaris/pull/11

### New Contributors

* @kristofser made their first contribution in https://github.com/statikbe/laravel-filament-solaris/pull/11

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.2.0...0.3.0

## v0.2.0 - 2026-05-26

- Transcribe/dictation toolbar button for the rich editor.
- GenerateAiAction for AI actions outside of the form context
- Refactor AiAction to AiFormAction for form input and output actions
- Add closure support to manually process output

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/compare/0.1.0...0.2.0

## Notes before 0.3.0

### Changed

- **Internal:** `AiGenerateAction`'s records-loop engine (chunk + reconcile + write)
  was extracted into a standalone, unit-tested `Support\Batch\BatchProcessor` with
  `generateResponse` / `persistRecord` / `BatchSink` seams. Behaviour is unchanged;
  this is the foundation for upcoming queued execution + failure reporting.
  
- **`AiGenerateAction` records-loop API breaking changes** (the action was not
  yet feature-complete enough for production use; this is a clean break):
  
  - `->prompt()` / `->handleUsing()` / `->sourceRecords()` closures receive
    `$rows` (array of batch rows) instead of `$row` (singular). Declaring `$row`
    throws `LogicException` at execute time.
  - `->handleUsing()` receives a `BatchResponse $data` instead of a raw assoc array
    in `forModel` mode. Read `$data->records` and `$data->failed`.
  - The auto-appended `## Current record` prompt block is replaced by `## Records`
    (array of N rows, possibly N=1) and `## Instructions` (the failure-reporting
    contract).
  - `AiGenerateActionFake::fakeEach()` expects BatchResponse-shaped entries
    (`{records, failed}`) in `forModel` mode instead of raw per-row dicts.
  - The deprecated `'records' => ...` closure named arg on `handleUsing` is removed.
  
- **Renamed `AiAction` → `AiFormAction`** (and `AiActionFake` → `AiFormActionFake`,
  `WithAiActionFake` → `WithAiFormActionFake`) to distinguish the form-filling
  action from the upcoming form-agnostic generation action. Breaking change;
  update imports and `AiFormAction::` calls accordingly.
  

### Added

- `AiGenerateAction` **run tracking**: `->trackBatchRuns()` (or `batch_tracking.enabled`,
  default off) persists a records-loop run to `solaris_batch_runs` +
  `solaris_batch_problems` (one `type: failure` row per failed input row, one
  `type: discard` row per unmatched/duplicate AI output — a full problem report)
  and fires `SolarisBatchStarted` / `SolarisBatchCompleted`. New `SolarisBatchRun` /
  `SolarisBatchProblem` models, `BatchRunStatus` enum, `DatabaseBatchSink` /
  `CompositeBatchSink`. Publish + run the package migrations. Internally the
  records-loop engine was already extracted to `Support\Batch\BatchProcessor`.
- `AiGenerateAction` `->onPartialFailure(...)` callback: invoked when a batched
  run finishes with one or more failed records, receiving `$failures`
  (`FailedRecord[]`), `$succeeded`, `$failed`, `$total`, and `$userInput` (plus
  Filament's `$livewire`/`$record`). Each `FailedRecord` now also carries
  `->input` — the originating source row (array or model) when recoverable — so
  failures can be retried or reported. The full failure manifest is additionally
  logged via `Log::warning` whenever rows fail, so failures are never silently
  dropped even without a callback. Whole-batch failures now thread the per-row
  identifier (previously `null` for createRecords). The manifest logging is
  configurable via `failure_logging.enabled` (default `true`,
  `FILAMENT_SOLARIS_FAILURE_LOGGING`) and `failure_logging.channel`.
- `AiGenerateAction` row batching: `->batchSize($n)` (default 10) controls how
  many source rows per AI call when the records loop fires. Massive cost reduction
  for enrichment jobs. New `BatchResponse` / `FailedRecord` / `BatchOutcome` DTOs
  in `src/Support/Batch/`. Schema gains a standardized `failed: [{identifier, reason}]`
  array — failures (AI-reported, silent drops, hallucinated identifiers) are
  aggregated into the batch summary notification. New
  `AiGenerateAction::assertCalledWithBatch(Closure)` fake helper.
- `AiGenerateAction` now sends user-uploaded files to the AI as attachments
  (Image/Audio/Document, auto-detected by MIME). Use `->attachmentField()`,
  `->attachmentFromUserInput()`, or `->attachments()` — same three-channel API
  as `AiFormAction`. Resolution is job-level: the same `Files\File[]` flows
  to every per-batch AI call in the records loop. `AiGenerateActionFake::recordCall`
  captures the resolved attachments; assert via
  `AiGenerateAction::assertCalledWithAttachments(Closure)`.
- `AiGenerateAction` now supports `UserInput` modals: `->userInput(UserInput::make()->fields([...]))`
  opens a Filament modal before the action runs, with modal values (a) auto-injected
  into the prompt as a `## User context` JSON block (top-level and per-batch in the
  records loop), and (b) available as a `$userInput` closure named-arg in
  `->prompt()`, `->handleUsing()`, and `->sourceRecords()`. Internal: `HasUserInput`
  trait split — `HasDefaultUserInput` extracted for the preset-default branch (only
  `HasPromptPipeline` consumers adopt it via `insteadof`; `AiGenerateAction` adopts
  the slim `HasUserInput` only). `AiGenerateActionFake::recordCall` signature gains
  an `array $userInput = []` third arg, with a new `assertCalledWithUserInput(Closure)`
  helper (forwarded via `AiGenerateAction::assertCalledWithUserInput()`).
- `AiGenerateAction` now supports `->temperature()`, `->maxTokens()`, `->maxSteps()`,
  and `->topP()` via the new shared `HasGenerationOptions` trait. Internal refactor:
  `HasPromptPipeline` and `AiGenerateAction` share generation-options +
  provider/timeout resolution machinery via the trait + a `SolarisAction` base;
  `HasPromptPipeline` keeps its preset-aware overrides. Resolved options are
  carried in a new `GenerationOptions` value object — the `$options` closure
  arg in `AiFormAction::assertCalledWith()` is now a `GenerationOptions`
  instance (read via `$options->temperature` etc., **not** `$options['temperature']`).
- `AiGenerateAction` per-record write-back & enrichment: new `->createRecords()` /
  `->updateRecords()` terminals + polymorphic `->sourceRecords()` source +
  `->promptContextColumns()` override. Imports rows → creates models; enriches
  existing models in place. Per-row AI calls with partial-failure handling and a
  single summary notification. Test with `AiGenerateAction::fakeEach([...])`.
- `AiGenerateAction->forModel()` schema accuracy: enum auto-detection from
  backed-enum casts (string- or int-backed), plus `->columnEnum()` (manual
  constraint) and `->columnHint()` (description) per-column overrides.
- `AiGenerateAction` — a form-agnostic AI action that generates structured data
  (a custom `->outputSchema()` or model-derived `->forModel()`) and passes the
  parsed result to a `->handleUsing()` closure. Enables AI-driven seeding,
  taxonomy generation, and info-gathering. Test with `AiGenerateAction::fake()`.
- Closure support with Filament dependency injection on `AiFormAction`'s `->prompt()`,
  `->sourceFields()`, and `->targetFields()`. Closures receive `$record` (and
  Filament's other injected args); `->prompt()` additionally receives
  `$sourceData`, `$userInput`, and `$locale`, and may return a string or a Blade
  view — e.g. `->prompt(fn ($record) => "Summarise for {$record->audience}")`.
- RichEditor toolbar dictation button: `DictationRichEditorPlugin` adds a dictate
  button to the editor toolbar that transcribes audio and inserts the text at the
  cursor. Enable globally via `transcription.enable_rich_editor_toolbar_btn` (or
  `FilamentSolarisPlugin::make()->enableRichEditorToolbarButton()`), or per editor
  with `->plugins([DictationRichEditorPlugin::make()])`. Test with
  `DictationToolbarAction::fake()`.

### Fixed

- `AiGenerateAction` hardening from a full code review (all on unreleased surface):
  - `forModel` `->handleUsing()` receives a `BatchResponse $data` and no longer
    leaks the synthetic `_index`/PK into its records; the docs' old `$records`
    handler-arg examples (a silent no-op against a real provider) are corrected.
  - Single-call `createRecords` now shares the records-loop write path: write
    failures become counted `FailedRecord`s surfaced to `->onPartialFailure()`,
    the log manifest, and the summary, and a success summary notification fires.
  - `->sourceRecords()` + `->handleUsing()` is rejected with a clear message
    (the handler never runs per batch).
  - A throwing `->onPartialFailure()` callback no longer aborts the run after
    writes have committed.
  - Prompt-closure `$rows` are now the same `->promptContextColumns()`-filtered
    view the AI sees — no leak of deliberately withheld columns.
  - `->count()` and `->batchSize()` closures now receive `$userInput`.
  - The `$row`-vs-`$rows` guard also runs on the single-call path.
  - Duplicate AI-echoed identifiers are distinguished from hallucinated ones.
  - Attachment-free actions can run `->execute()` headless (no Livewire host).
  

## v0.1.0 - 2026-05-21

### What's Changed

First release 🎉

* Update laravel/ai requirement from ^0.1 to ^0.2 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/1
* Update laravel/ai requirement from ^0.3 to ^0.4 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/4
* Update laravel/ai requirement from ^0.4 to ^0.5 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/6
* Update laravel/ai requirement from ^0.5 to ^0.6 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/8
* Bump ramsey/composer-install from 3 to 4 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/2
* Bump actions/setup-node from 4 to 6 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/3
* Bump dependabot/fetch-metadata from 2.5.0 to 3.1.0 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/7
* Update laravel/ai requirement from ^0.6 to ^0.7 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/9
* Update orchestra/testbench requirement from ^10.0.0||^9.0.0 to ^11.1.0 by @dependabot\[bot\] in https://github.com/statikbe/laravel-filament-solaris/pull/10

### New Contributors

* @dependabot\[bot\] made their first contribution in https://github.com/statikbe/laravel-filament-solaris/pull/1

**Full Changelog**: https://github.com/statikbe/laravel-filament-solaris/commits/0.1.0

## \[0.1.0\] - 2026-05-14

Initial public release. Solaris ships as `0.x` while [`laravel/ai`](https://github.com/laravel/ai) is pre-1.0 — see [Versioning](README.md#versioning) for the coupling.

### Added

- **`AiFormAction`** — Filament `Action` that reads source fields, sends them to an AI provider via `laravel/ai`, and writes structured responses back into one or more target fields.
- **`ImageGenerationAction`** — generates images via the `laravel/ai` Image API and writes them to a `FileUpload` (or `SpatieMediaLibraryFileUpload`) field; supports OpenAI `gpt-image-1`, DALL·E, and any provider laravel/ai exposes.
- **`DictationFieldAction`** — modal-based audio recording + transcription, attached to any Filament `Field` via `->hintAction(...)` (universal) or `->suffixAction(...)` (TextInput). Auto-resolves the host field as the write-back target. Optional AI post-processing of the transcript via `->preset()` / `->prompt()`. The recording/transcription mechanics live in a `HandlesDictation` trait so future variants (e.g. a `DictationToolbarAction` for `RichEditor` toolbar buttons) can reuse them.
- **Component factories** — `Select`, `Radio`, `TextInput`, `Textarea`, `CheckboxList`, `Toggle`, `RichEditor`, `FileUpload`, `SpatieMediaLibraryFileUpload`. Custom factories registerable via facade or config.
- **Tunable option matching** — the Select/CheckboxList resolution chain's fuzzy step now uses a **length-relative** Levenshtein threshold (`option_matching.fuzzy_threshold`, default `0.25`) instead of an absolute `≤ 3`, with a `fuzzy_min_length` (default `4`) floor so short values can't fuzzy-flip ("cat" → "car"). Fuzzy can be disabled globally or per field (`->targetFuzzyMatching($field, false)`, `->targetFuzzyThreshold($field, 0.15)`, plus plugin `->optionFuzzyMatching()/...`). Every inexact match (substring or fuzzy) dispatches `SolarisOptionMatched` (field, ai value, matched key/label, strategy, distance) so apps can detect misclassification in production. **Behavior change:** some matches the old absolute threshold accepted now fall through unmatched — the correct direction, but worth noting if you relied on loose short-string matching. See [Option Matching](documentation/factories.md#option-matching).
- **Presets** — `SummaryPreset`, `ClassificationPreset`, `TranslationPreset`, `GenerationPreset` for common prompt patterns.
- **Prompt builders** — inline strings, Blade views, or custom `PromptBuilder` classes.
- **Preview modal** — show AI output before applying via `->withPreview()` + `InteractsWithSolarisPreview` trait on the Livewire component.
- **Conversational refinement** — `->conversational()` enables a chat-style refinement loop in the preview modal, backed by `laravel/ai`'s `RemembersConversations` when an authenticated user is present.
- **Attachments** — three input channels (parent-form `FileUpload`, `UserInput` modal, programmatic Closure) shared between text and image actions. Auto-detects `Image` / `Audio` / `Document` by MIME with extension fallback.
- **Generation options** — `temperature()`, `maxTokens()`, `maxSteps()`, `topP()` fluent setters across action / preset / config layers.
- **Provider / model / timeout overrides** — per-action, per-preset, and package-wide config defaults; separate defaults for transcription and image generation.
- **Locale support** — per-action `->locale()` override; configurable supported-locale list for the translation preset.
- **Testing fakes** — `AiFormAction::fake()`, `DictationFieldAction::fake()`, `ImageGenerationAction::fake()` with assertion helpers (`assertCalled`, `assertCalledWith`, `assertCalledTimes`).
- **Abstract `SolarisAction` base** — form-agnostic AI core (provider/timeout/executeAiCall/preview state) so future non-form actions can build on the same foundation without inheriting form-field assumptions.
- **Usage-tracking events** — `SolarisResponseReceived` and `SolarisResponseFailed` fire after every AI call (text, image, transcription) with the laravel/ai `Usage` payload plus Solaris context (action name, provider, model, duration, user, Livewire component). No built-in persistence; apps wire a listener. The fakes dispatch synthetic events so listeners can be tested without a real provider. Sample listener in [Usage Tracking](documentation/usage-tracking.md).
- **`FilamentSolarisPlugin`** — per-panel configuration via the idiomatic `$panel->plugin(...)` pattern. Every Tier-1/2 config key (provider, model, timeout, text-gen options, transcription, image generation, logging, locales, icons, tone, preset overrides) has a fluent setter. Panel-level visibility gate via `->visible(bool|Closure)` / `->disabled()` is registered as `->hidden(...)` on every Solaris action — hard-AND with the action's own visibility so consumers can't accidentally bypass it. Falls through to `config/filament-solaris.php` outside panel context (CLI, queued jobs). See [Per-Panel Configuration](documentation/configuration.md#per-panel-configuration-plugin).

### Config-file shape

The published `config/filament-solaris.php` groups related keys into nested arrays — `icons`, `locale`, `prompt_logging`, `ai`, `transcription`, `image_generation`, `option_matching` — plus standalone `factories`, `max_options`, `default_tone`, `preset_providers`. If you held onto a previous unreleased copy of the config, the dot-notation mapping is:

| Old (flat) | New (nested) |
|---|---|
| `action_icon`, `dictation_icon`, `image_generation_icon`, `conversation_send_icon`, `conversation_attachment_icon` | `icons.action`, `icons.dictation`, `icons.image_generation`, `icons.conversation_send`, `icons.conversation_attachment` |
| `default_locale`, `supported_locales` | `locale.default`, `locale.supported` |
| `prompt_logging_enabled`, `prompt_logging_channel` | `prompt_logging.enabled`, `prompt_logging.channel` |
| `default_provider`, `default_model`, `default_timeout`, `default_temperature`, `default_max_tokens`, `default_max_steps`, `default_top_p` | `ai.default_provider`, `ai.default_model`, `ai.default_timeout`, `ai.default_temperature`, `ai.default_max_tokens`, `ai.default_max_steps`, `ai.default_top_p` |
| `default_transcription_provider`, `default_transcription_model`, `default_transcription_timeout` | `transcription.default_provider`, `transcription.default_model`, `transcription.default_timeout` |
| `default_image_*` | `image_generation.default_*` (drops the `image_` prefix on the leaf) |

Public PHP setters (`->defaultProvider()`, `->actionIcon()`, etc.) are unchanged.

### Notes

- Requires `php ^8.3`, `filament/filament ^4.2 || ^5.0`, `laravel/ai ^0.6`.
- Suggests `ext-intl` (for human-readable locale display names in `TranslationPreset`; without it, raw locale codes are shown unless a translation entry is published).
- Tagged `0.1.0` rather than `1.0.0` because `laravel/ai` is still pre-1.0; see [Versioning](README.md#versioning).
