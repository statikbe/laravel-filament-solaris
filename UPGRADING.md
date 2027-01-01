# Upgrading

## From 0.7.x to 0.8.0

0.8.0 adds [strict schemas](documentation/configuration.md#strict-schemas--strictschema) and
[provider options](documentation/configuration.md#provider-options--provideroptions), both off until you use them,
and fills [repeaters](documentation/ai-form-action.md#repeaters) or changes their items. [Presets](documentation/presets.md) work on `AiGenerateAction` and `AiGenerator` too.

1. **If you published the config**, add `'default_strict_schema' => false` to the `ai` block when you want to set
   it there. Without it the default is off. Add `Repeater::class => RepeaterFactory::class` to the `factories` as
   well: without it a repeater can't be a target field.
2. **Tests that fake `SolarisAgent` themselves** (`SolarisAgent::fake()`) don't catch calls with a strict schema:
   those use `StrictSolarisAgent`. Solaris's own fakes catch both.
3. **`->updateRecords()` with `->fieldMetadata()` no longer empties a nullable column the AI has nothing for:** it
   keeps its value. So the AI can't empty one on purpose there; do that in your own code, or leave the metadata off.
4. **Selects with `->relationship()` give the AI other options than before in two cases**, both as documented now:
   - `->targetScope()` also narrows a select that isn't searchable. It was ignored there.
   - A searchable select gives every option the user can pick (the first 10,000), by the field's own query. On an
     existing record the AI only saw the one that was selected, and with `->preload()` the first 50.
5. **A repeater as a source field** gives its items as a list with the labels of their fields. Before it was the raw
   state, with item keys and every attribute of a record. Your own `->sourceScope()` still gets the raw state.
6. **Rebuild your Filament theme:** the preview of a repeater uses new Tailwind classes. If you published the view
   `components/refinement-attachments`, publish it again: attaching a file in the preview chat didn't work.

7. **If your custom factory has a method** called `configure`, `prepare`, `overwrites`, `changesNothing`, `mapValues`,
   `writeState`, `startingPoint`, `toSourceContext`, `toAiValue` or `readsRawState`, rename it: the base
   `ComponentFactory` has those now. Most are there for you to
   [override](documentation/factories.md#custom-factories).

8. **A prompt builder that implements `PromptBuilder` directly** needs a new method, `callSettings()`. Return
   `new PromptCallSettings`, or extend `AbstractPromptBuilder`, which has it.
9. **`TranslationPreset` with a `language` field in the user input** translates into the language the user picked, not
   into that of `->language()`.

## From 0.6.x to 0.7.0

0.7.0 adds [run data](documentation/ai-generate-action.md#run-data--rundata),
[fixed attributes](documentation/ai-generate-action.md#fixed-attributes--fixedattributes) on created
records, queued class handlers without source rows,
[field labels](documentation/ai-generate-action.md#field-labels--fieldlabels) in the review, and notifications
that say [why a run failed](documentation/ai-generate-action.md#completion-handlers). `AiGenerator` can
[continue a conversation](documentation/ai-generator.md#conversational-calls). There is no new migration.

1. **Check closure `->queued()` calls on `forModel()` handlers without `->sourceRecords()`.** When the
   closure returns true, the run is now queued if the handler is a class. Before, it silently ran
   inline. A closure handler still runs inline. So, with a class handler:
   - you need a queue worker and Laravel's `job_batches` table;
   - a closure `completionMessage()` is refused there: use a class implementing `CompletionMessage`;
   - the other [limits of queued runs](documentation/ai-generate-action.md#large-imports---queued) apply
     too: no closure sanitizers without a configurator, and attachments a worker can read;
   - with `->withPreview()`, the review is on the review page and the approve runs on the queue.
2. **Ids you passed as user input** (the parent of an import, say) were part of the prompt. Move them
   to `->runData()`.
3. **`forModel()` now reads the columns on the model's own database connection**, not the default one.
4. **`$record` is no longer empty in the closures of an action that sets an AI model** with
   `->provider('anthropic', 'claude-…')`. A subclass that read or set `$this->model` for the AI model now
   uses `$this->aiModel`; `->model()` is only Filament's own.
   **Approve or discard open reviews of such an action before you upgrade**, if it sits on a page with a
   record. 0.6 didn't store which record the review belonged to, so the action no longer finds it.
5. **Error notifications say more.** Check tests that assert on them, and translations you published:
   - `notifications.batch_partial_failure` no longer ends with "— check logs", and `notifications.timeout`
     has a new text. Remove your published copies to get the new ones.
   - New keys: `failure_reasons.*`, `notifications.batch_failed_without_rows` and
     `notifications.staging_failed_without_rows`. A failed run without source rows uses the last two, so
     without counts.
   - A timeout, no connection, missing credits and a wrong API key no longer show `notifications.error`.
     `AiFormAction::fakeTimeout()` shows `notifications.timeout`.
6. **Queued runs with failures now write to the [failure log](documentation/configuration.md#failure-logging)**,
   one entry per run, and missing credits or a wrong API key are `report()`ed.
7. **If you published the review views** (`review/row`, `review/problem`): they get `$run` and use
   `$run->fieldLabel()`. Your copies keep working, without the labels.
8. **The chat of an `AiFormAction` preview runs through `AiGenerator`**, like the first call. Only subclasses
   notice: overrides of `configureAgent()`, `applyGenerationOptions()` and `resolveAiCallParams()` (removed)
   and of `executeAiCall()` and `resolveAttachmentsForTurn()` no longer affect it. Override `buildPipelineGenerator()`, which now counts for the
   chat too.

## From 0.5.x to 0.6.0

0.6.0 shows the files of a reviewed run beside its rows, and deletes them when the review closes.
There is no new migration.

**Requires Filament 5.12 or later** (was `^5.0`). Update Filament first: on older versions the review
could not open.

1. **Check the review disk.** Uploads of reviewed runs are now stored on a disk, `local` by default.
   With more than one web server or queue worker host, set `FILAMENT_SOLARIS_REVIEW_DISK` to a
   private disk they all share, such as S3. If you published the config, first add the
   `batch_tracking.review.files` block: without it the variable is ignored. See
   [Configuration › Review files](documentation/configuration.md#review-files).
2. **Prune abandoned reviews.** They keep their files. Set `staged_after_days` or `--staged-days`.
   This window now also prunes runs with review files that were interrupted while `Processing` or `Staging`.
3. **Rebuild your Filament theme** (`npm run build`): the review uses new Tailwind classes.
4. **Comments in the overlay now send the files**, as on the review page. This costs more tokens.
5. **Tests of staged runs:** `assertCalledWithAttachments()` now gets `Stored*` files instead of
   `Base64*` files. See [Testing](documentation/testing.md#reviewing-staged-rows).
6. **Uploads in the user input** that aren't stored (`->storeFiles(false)`) are no longer part of
   the prompt. Send them with `attachmentFromUserInput()`. A run keeps an empty array in place of
   each, so a refine turn, an approve or a queue worker can't read the file. See
   [AiGenerateAction › User Input](documentation/ai-generate-action.md#user-input).
7. **A single `FileUpload` with `->storeFiles(false)`** bound with `attachmentFromUserInput()` is now
   sent to the AI. Before, it was silently dropped.
8. **A preset path in an action's upload field** (`->fillForm()`, `->default()`, `$set()`) now fails
   validation, as a changed request could put any path there. Allow it on the field with
   `->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => …)`. An upload field in
   a modal gets this protection from Solaris, also with `preventFilePathTampering(false)`.
   The same goes for a modal that is submitted again after your own `->before()` hook halted it: the
   first submit stored the upload, so the field now holds a path. Use `->storeFiles(false)` or
   `allowFilePathUsing` on such a field.
9. **Fields bound with `attachmentField()`:** add `->preventFilePathTampering()` to them. Solaris now
   respects it, but does not turn it on. A name without a form field behind it (a key you only set in
   `$data`) now only passes uploads, no paths. Send a stored file with `attachments()` instead, from a path the
   browser can't change. See
   [Security › Paths in upload fields](documentation/security.md#paths-in-upload-fields).
10. **`SpatieMediaLibraryFileUploadFactory`** no longer reads a string as a path, only as a media UUID.

Approve or discard open reviews with files before you upgrade. Their files are not moved to the review
disk: a comment on one still stores an unencrypted copy in laravel/ai's conversation table, and on MySQL
it can fail.

Reviews already closed on 0.5.x keep their files inside the run's encrypted config until
`solaris:prune-batches --days=N` prunes the run.

## From 0.4.x to 0.5.0

0.5.0 is a large release: the headless `AiGenerator` (records loop, queue, retries, handlers,
collected results), reviewing generated rows before they are written (review overlay and review
pages), field metadata on the generate side, and test fakes built on laravel/ai's own fakes. Most
of it is additive. This page lists what you **must** do; the release notes list everything.

### 1. Before you upgrade: drain your queues

Let your queue workers finish every Solaris job (`ProcessChunkJob`, `FinalizeRun`) before you
deploy. Jobs serialised by 0.4.x are not guaranteed to run on 0.5.0.

### 2. Dependencies

| Package | 0.4.x | 0.5.0 |
|---|---|---|
| `filament/filament` | `^4.2 \|\| ^5.0` | `^5.0` — Filament 4 is no longer supported |
| `laravel/ai` | `^0.11` | `^1.4.2` |
| PHP / Laravel | `^8.3` / 12.41+ or 13 | unchanged |

laravel/ai 1.x renamed the usage token fields: `$event->usage->promptTokens` / `completionTokens`
are now `inputTokens` / `outputTokens` (cache and reasoning fields live on `TextUsage`). Update your
`SolarisResponseReceived` listeners. `SolarisPromptLogger::logUsage()` now logs `input_tokens` /
`output_tokens`.

If you published laravel/ai's conversation tables under 0.x, upgrade them: laravel/ai 1.x changed
their schema and ships no upgrade migration (`Unknown column 'participant_type'` on the first review
refine). See [Configuration › Staged rows](documentation/configuration.md#staged-rows).

### 3. Migrations

Publish the package migrations again and run the new ones:

```bash
php artisan vendor:publish --tag="filament-solaris-migrations"
php artisan migrate
```

New since 0.4.x (each upgrade migration skips what already exists):

| Migration | For |
|---|---|
| `create_solaris_batch_results_table` | collected results (`->collectResults()`) |
| `add_conversation_id_to_solaris_batch_runs_table` | review refine turns |
| `create_solaris_staged_records_table` | rows awaiting review (`->withPreview()` on `AiGenerateAction`, `stageInline()` / `stageQueued()`) |
| `add_is_error_to_solaris_batch_problems_table` | hiding exception messages from reviewers |
| `add_metadata_to_solaris_staged_records_table` | field metadata on staged rows |
| `add_edited_fields_to_solaris_staged_records_table` | editing staged rows by hand |

Reviews also need laravel/ai's conversation tables (`php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"`; laravel/ai has no tag for its migrations, so this also publishes its config and stubs when you don't have them yet).

### 4. Configuration

New keys under `batch_tracking` are optional and have defaults: `database.tables.results` /
`staged_records`, `pruning.staged_after_days`, `review.notify`, `queue.name` / `connection` /
`throttle_window`, `results.summary_limit`, `retries.max_wait`. Compare your published config with
the package's `config/filament-solaris.php`.

Removed: `locale.default` (never read), with `FilamentSolarisConfig::getDefaultLocale()` and
`FilamentSolarisPlugin::defaultLocale()`. Prompts use the action's `->locale()` or
`app()->getLocale()`.

**Icons.** Every icon Solaris draws is now configurable (see [Configuration › Icons](documentation/configuration.md#icons)).
The `icons` keys use dot notation, and the package config ships no defaults (they live on
`SolarisIcon`). If you published the config, rename your keys, or drop the entries you didn't change:

| 0.4.x key in `icons` | 0.5.0 key in `icons` |
|---|---|
| `action` | `action.ai` |
| `dictation` | `action.dictation` |
| `image_generation` | `action.image-generation` |
| `conversation_send` | `conversation.send` |
| `conversation_attachment` | `conversation.attachment` |

Old keys are ignored. Removed, with no replacement on the plugin (icons are global now: use the
`icons` config or `FilamentIcon::register(['solaris::<value>' => ...])`):
`FilamentSolarisPlugin::actionIcon()`, `dictationIcon()`, `imageGenerationIcon()`,
`conversationSendIcon()`, `conversationAttachmentIcon()`, and the config getters
`FilamentSolarisConfig::getActionIcon()`, `getDictationIcon()`, `getImageGenerationIcon()`,
`getConversationSendIcon()`, `getConversationAttachmentIcon()`. `php artisan solaris:icons` lists
every icon and its value.

The review pages are off by default: enable them with `FilamentSolarisPlugin::make()->reviews()`.
Solaris's Blade views still need the Tailwind `@source` line from the README.

### 5. `AiGenerator` (headless)

The batch setters moved onto value objects: `Rows` (input), `Create` / `Update` / `Handle` (where
results go) and `Inline` / `Queued` (how it runs). `AiGenerateAction`'s public API is unchanged.

| Removed | Replacement |
|---|---|
| `sourceRecords($rows)` | `->inputRows(Rows::from($rows))` |
| `count($n)` | `->inputRows(Rows::generate($n))` |
| `batchSize($n)` | `Rows::from(...)->perCall($n)` |
| `promptContextColumns($cols)` | `Rows::from(...)->context($cols)` |
| `userInput($input)` | `Rows::...->userInput($input)` |
| `createRecords()` / `updateRecords()` | `->resultsTo(Create::records())` / `->resultsTo(Update::records())` |
| `trackBatchRuns()` | `->runInline(Inline::make()->track())` (queued runs always track) |
| `onCompletion($h)` / `withFailureReport($b)` | on `Inline::make()` / `Queued::make()` |

- Configuration mistakes (`runQueued()` without a destination, a destination without `forModel()`,
  `forModel()` with `->schema()`) throw `InvalidArgumentException` instead of `RuntimeException`.
- `commit()` of a reviewed run returns `BatchSummary|SolarisBatchRun` (a queued-staged run is
  approved on the queue).
- Batch run rows must come from `SolarisBatchRun::start()`; a run row made by hand (for example in
  tests) breaks finalization.

### 6. `AiGenerateAction`

- `->forModel()` + `->handleUsing()` without `->sourceRecords()` is now a from-scratch batch run:
  the handler receives `RowResult[]` (as `$rows`, `$data` is an alias) and reads `$row->output`; a
  class handler implements `ChunkHandler`; a throwing handler fails the rows (`handler error: …`)
  instead of showing a notification; the batch completion notification shows after the run (turn it
  off with `->onCompletion([])`). A custom `->outputSchema()` single call is unchanged.
- Validation of `->outputSchema()` with `->forModel()`, `->createRecords()` / `->updateRecords()`
  without `->forModel()`, and `->updateRecords()` without `->sourceRecords()` throws
  `InvalidArgumentException` (was `RuntimeException`).
- `->conversational()` throws when the action is configured, not when it is clicked.
- A `fn ($row)` prompt or `->rowAttachments()` closure fails with Filament's
  `BindingResolutionException`: declare `$rows` (or `$source` on `->rowAttachments()`).
- `->withPreview()` now stages the rows and opens a review (the review page when a panel has the
  review pages, otherwise the overlay) instead of being rejected.

### 7. Tests

The fakes now run on laravel/ai's fakes and through the real code paths. In short — details in
[Testing](documentation/testing.md):

- Fake every action a test triggers: an unfaked AI call fails with `No Solaris fake for <class>`.
- Use the `With…Fake` traits (one per fake you use); they reset through `tearDown…()` and need a
  test case extending Laravel's or Testbench's `TestCase`.
- Fake a headless `AiGenerator` run with `AiGenerator::fake()` / `fakeEach()`; `AiGenerateAction::fake()`
  no longer answers it. The undocumented `responseGenerator()` seams are gone.
- Don't mix laravel/ai's own fakes with Solaris fakes (a `LogicException` says so).
- `fakeError()` / `fakeTimeout()` show the real generic error notification; dictation and image
  fakes run the real path (see the testing docs for `ImageGenerationAction::fake()` and
  `DictationFieldAction::assertProcessedWith()`).
- Removed: `AiFormActionFake::forAction()`, `AiGenerateActionFake::getResponse()` (use `nextResponse()`).

### 8. Subclasses and custom factories

- `ComponentFactory::toFormValueFromFile()` gained `?string $disk = null, ?string $directory = null,
  ?string $visibility = null`.
- `SolarisAction::executeAiCall()` gained a last `?AiCallDescriptor $descriptor = null`, and the
  protected `AiGenerator::callAgent()` a last `array $rows = []`: add and pass them on.
- Removed protected methods: `HasPromptPipeline::runFakePipeline()` / `createAgent()` (override
  `buildPipelineGenerator()` instead), `SolarisAction::dispatchResponseReceived()` /
  `dispatchResponseFailed()` (listen to the events), `AiGenerateAction::enrichBatchWithIdentifier()`
  and the fake helpers listed in the release notes.
- Overrides of `configureAgent()`, `applyGenerationOptions()` and `executeAiCall()` no longer affect
  the first `AiFormAction` / `DictationFieldAction` call (it runs through `AiGenerator`); they still
  apply to `refine()` and the other actions.
