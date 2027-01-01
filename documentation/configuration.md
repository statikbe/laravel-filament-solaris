# Configuration

Publish the config file:

```bash
php artisan vendor:publish --tag="filament-solaris-config"
```

This creates `config/filament-solaris.php` with all available options. The file is organised into semantic groups: `icons`, `locale`, `prompt_logging`, `failure_logging`, `batch_tracking`, `ai`, `transcription`, `image_generation`, `option_matching`, plus standalone top-level keys (`factories`, `max_options`, `default_tone`, `preset_providers`).

For per-panel overrides see [Per-Panel Configuration](#per-panel-configuration-plugin): the provider, generation, transcription, image, option-matching, logging, locale, icon, tone, preset and queue settings have a matching plugin setter. The `failure_logging` and `batch_tracking` keys (apart from the queue) are global.

## Factory Map

Maps Filament component classes to their AI factory classes. The package auto-detects component types and uses the appropriate factory. You can add custom mappings here or via `FilamentSolaris::registerFactory()` in a service provider.

```php
'factories' => [
    Select::class => SelectFactory::class,
    Radio::class => RadioFactory::class,
    // Add your own...
    \App\Components\ColorPicker::class => \App\Factories\ColorFactory::class,
],
```

## Max Options

The threshold above which `SelectFactory` and `CheckboxListFactory` switch from a strict enum schema to free-text with fuzzy matching. Default: `100`.

```php
'max_options' => 100,
```

## Option Matching

Tunes how free-text AI answers are resolved back to Select/CheckboxList option keys. See [Component Factories → Option Matching](factories.md#option-matching) for behaviour and the per-field/per-panel overrides.

```php
'option_matching' => [
    'fuzzy' => true,            // master on/off for the Levenshtein fuzzy fallback
    'fuzzy_threshold' => 0.25,  // max edit distance as a fraction of the longer string
    'fuzzy_min_length' => 4,    // values/labels shorter than this skip fuzzy entirely
],
```

## Icons

Every icon Solaris renders — action buttons, the dictation and preview modals, the review table, tabs, badges and links, the problems table, the Reviews navigation item — is a case of `Statikbe\FilamentSolaris\Enums\SolarisIcon` and a Filament icon alias `solaris::<value>`. Override any of them in the config, keyed by the case value; anything not listed keeps its default. Values are an icon name string (any installed Blade icon set) or a `BackedEnum` such as `Heroicon`.

```php
use Filament\Support\Icons\Heroicon;

'icons' => [
    'action.ai' => Heroicon::OutlinedBolt,
    'navigation.reviews' => 'heroicon-o-check-badge',
    'review.tab.ready' => 'phosphor-check-circle',
],
```

Or use Filament's own alias system from a service provider; it wins over the config:

```php
use Filament\Support\Facades\FilamentIcon;

FilamentIcon::register([
    'solaris::action.ai' => Heroicon::OutlinedBolt,
]);
```

The overrides are global: they apply to every panel (there are no per-panel icon setters on the plugin). An icon set on one instance still wins over both — an action's own `->icon()`, or `DictationRichEditorPlugin::make()->icon()`.

List every icon with its alias, default, current value and where it appears:

```bash
php artisan solaris:icons
php artisan solaris:icons --json   # e.g. to let an LLM remap them to another icon set
```

| Value | Default | Where |
|---|---|---|
| `action.ai` | `Heroicon::OutlinedSparkles` | Button of the AI actions (AiFormAction, AiGenerateAction) that generate content with AI. |
| `action.dictation` | `Heroicon::OutlinedMicrophone` | Button of the dictation action next to a field, and the dictation button in the rich editor toolbar. |
| `action.image-generation` | `Heroicon::OutlinedPhoto` | Button of the image generation action that generates an image with AI. |
| `dictation.record` | `heroicon-o-microphone` | Round record / stop button in the dictation modal, before the recording is uploaded. |
| `dictation.uploaded` | `heroicon-o-check` | Round button in the dictation modal once the recording is uploaded and transcribed. |
| `preview.field-metadata` | `heroicon-m-information-circle` | Marker next to a field in the preview modal whose AI metadata (confidence, reasoning) shows in a tooltip. |
| `conversation.send` | `Heroicon::OutlinedPaperAirplane` | Send button of the refinement message in the conversational preview modal. |
| `conversation.attachment` | `Heroicon::OutlinedPaperClip` | Attach-files button of the refinement message in the conversational preview modal. |
| `navigation.reviews` | `Heroicon::OutlinedClipboardDocumentCheck` | Sidebar navigation item of the Reviews page: the staged AI runs awaiting review. |
| `unfinished-reviews.modal` | `Heroicon::OutlinedClock` | Icon of the modal that lists unfinished reviews before a new run starts. |
| `unfinished-reviews.resume` | `Heroicon::ArrowUturnRight` | Resume button of an unfinished review in the unfinished-reviews modal. |
| `review.close.confirm` | `Heroicon::OutlinedExclamationTriangle` | Icon of the confirmation asked when closing a review that is still open (keep it or discard it). |
| `review.tab.all` | `heroicon-o-queue-list` | Review table tab "All": every staged row of the run. |
| `review.tab.ready` | `heroicon-o-check-circle` | Review table tab "Ready": rows that will be written on approve. |
| `review.tab.needs-attention` | `heroicon-o-exclamation-triangle` | Review table tab "Needs attention": rows with a field whose AI metadata asks for a look. |
| `review.tab.failed` | `heroicon-o-x-circle` | Review table tab "Failed": rows the AI could not generate. |
| `review.tab.commented` | `heroicon-o-chat-bubble-left` | Review table tab "Commented": rows with a draft comment for the next refine turn. |
| `review.tab.excluded` | `heroicon-o-eye-slash` | Review table tab "Excluded": rows left out of the write. |
| `review.column.draft` | `Heroicon::ChatBubbleLeftEllipsis` | Review table column marking a row that has a draft comment. |
| `review.column.changed` | `Heroicon::Sparkles` | Review table column marking a row the AI changed in the last refine turn. |
| `review.badge.edited` | `Heroicon::PencilSquare` | Badge on a value edited by hand, in the row modal and in the row history. |
| `review.badge.sent-to-all` | `heroicon-m-queue-list` | Badge in the row history on a message that was applied to all rows. |
| `review.errors` | `heroicon-o-exclamation-triangle` | Callout above the review table telling how many rows failed with an error. |
| `review.files.toggle` | `Heroicon::OutlinedPaperClip` | Button beside the review table that shows or hides the files the run was generated from. |
| `review.files.download` | `Heroicon::OutlinedArrowDownTray` | Download link of a file the run was generated from, beside the review table and in the row modal. |
| `review.row.open` | `Heroicon::Eye` | Icon button that opens a row: in the review table and in the problems table. |
| `review.row.exclude` | `Heroicon::EyeSlash` | Exclude action on a review row (table, row modal and bulk action): leaves the row out of the write. |
| `review.row.include` | `Heroicon::Eye` | Include action on an excluded review row (table, row modal and bulk action): puts the row back. |
| `review.row.previous` | `Heroicon::ChevronLeft` | Previous button in the review row modal: opens the row above in the table. |
| `review.row.next` | `Heroicon::ChevronRight` | Next button in the review row modal: opens the row below in the table. |
| `review.row.edit` | `Heroicon::PencilSquare` | Edit button in the review row modal: switches the proposed values to inputs. |
| `review.row.save` | `Heroicon::Check` | Save changes button in the review row modal: stores the values edited by hand. |
| `review.bulk.comment` | `Heroicon::ChatBubbleLeftEllipsis` | Bulk action on the review table that adds a comment to the selected rows. |
| `review.bulk.clear-draft` | `Heroicon::XMark` | Bulk action on the review table that clears the draft comments of the selected rows. |
| `review.run.submit` | `Heroicon::PaperAirplane` | Submit review button: sends the commented rows to the AI for a refine turn. |
| `review.run.apply-to-all` | `Heroicon::QueueList` | Apply to all rows button: sends the general message to every row of the tab. |
| `review.run.apply-to-all-confirm` | `Heroicon::PaperAirplane` | Icon of the confirmation asked before applying the general message to all rows. |
| `review.run.approve` | `Heroicon::Check` | Approve button: writes the ready rows of the run. |
| `review.run.discard` | `Heroicon::Trash` | Discard button of a staged run: on the review and in the unfinished-reviews modal. |
| `review.run.back` | `heroicon-o-arrow-left` | Back link on the review page of a closed run, to the Reviews list. |
| `problems.tab.all` | `heroicon-o-queue-list` | Problems table tab "All": every problem of the run. |
| `problems.kind.failure` | `heroicon-o-x-circle` | Problems table tab "Failed": rows the AI could not generate. |
| `problems.kind.discard` | `heroicon-o-minus-circle` | Problems table tab "Discarded": AI output that was dropped (e.g. an unknown identifier). |
| `problems.kind.hook-error` | `heroicon-o-exclamation-triangle` | Problems table tab "Hook error": rows whose after-written hook threw. |
| `problems.error` | `heroicon-m-exclamation-triangle` | Marker on a problem caused by an error (an exception) rather than an AI answer. |
| `problems.download` | `Heroicon::OutlinedArrowDownTray` | Download buttons of the failure report (CSV, XLSX) above the problems table. |


## Locale

Prompts use `app()->getLocale()`; individual actions can override this with `->locale()`.

`supported` lists the locales available for the `TranslationPreset` language selector.

**Fallback chain** (first non-null wins):
1. Runtime: `FilamentSolaris::setLocales([...])` in a service provider
2. `locale.supported` config key
3. `config('app.supported_locales')`
4. `[config('app.locale')]` (single-locale fallback)

Accepts a flat array or key-value array:

```php
'locale' => [
    // Flat — display names resolved automatically via intl extension
    'supported' => ['en', 'nl', 'fr'],  // default: null (falls through the chain above)

    // Or key-value — display names used as-is
    // 'supported' => ['en' => 'English', 'nl' => 'Dutch', 'fr' => 'French'],
],
```

## Default Tone

The default tone used by presets like `SummaryPreset` and `GenerationPreset`. Individual presets can override this with `->tone()`.

```php
'default_tone' => 'neutral',
```

## Prompt Logging

Log the composed prompt, JSON schema, and per-call `Usage` via Laravel's logger. Useful for debugging during development. Should be disabled in production.

```php
'prompt_logging' => [
    'enabled' => (bool) env('FILAMENT_SOLARIS_PROMPT_LOGGING', false),
    'channel' => null, // null = default Laravel log channel
],
```

Custom loggers can also be registered via `FilamentSolaris::registerLogger()` in a service provider.

## AI Defaults

Defaults for text-generation AI calls. When a value is `null`, the `laravel/ai` default (`config('ai.default')`) is used — or the agent's PHP attributes for the generation options.

```php
'ai' => [
    'default_provider' => null,
    'default_model' => null,
    'default_timeout' => null,       // seconds; null = laravel/ai default (60s)
    'default_temperature' => null,   // float, e.g. 0.7
    'default_max_tokens' => null,    // int, hard cap on output tokens
    'default_max_steps' => null,     // int, max tool-call steps
    'default_top_p' => null,         // float, nucleus sampling
    'default_strict_schema' => false, // the provider has to follow the response schema, see below
],
```

Supports all provider shapes accepted by `laravel/ai`:

```php
// Single provider string
'ai' => ['default_provider' => 'openai'],

// Provider + model
'ai' => [
    'default_provider' => 'anthropic',
    'default_model' => 'claude-sonnet-4-5-20250514',
],

// Failover array — tries providers in order
'ai' => [
    'default_provider' => ['openai' => 'gpt-4o', 'anthropic' => 'claude-sonnet-4-5-20250514'],
],
```

### Resolution Chain

Provider, model, and timeout are each resolved with a priority chain (highest wins):

**Provider & model:**
1. Action-level `->provider()`
2. Preset-level `->provider()` on the preset object
3. Config `preset_providers[PresetClass]` provider/model
4. Config `ai.default_provider` / `ai.default_model`
5. laravel/ai default (`config('ai.default')`)

**Timeout:**
1. Action-level `->timeout()`
2. Config `preset_providers[PresetClass]` timeout
3. Config `ai.default_timeout`
4. laravel/ai default (60s)

**Generation options (`temperature`, `max_tokens`, `max_steps`, `top_p`, `strict_schema`):**
1. Action-level `->temperature()` / `->maxTokens()` / `->maxSteps()` / `->topP()` / `->strictSchema()`
2. Preset-level method on the preset object (e.g. `SummaryPreset::make()->temperature(0.3)`)
3. Config `preset_providers[PresetClass]` `temperature` / `max_tokens` / `max_steps` / `top_p` / `strict_schema`
4. Config `ai.default_temperature` / `ai.default_max_tokens` / `ai.default_max_steps` / `ai.default_top_p` / `ai.default_strict_schema`
5. Agent PHP attributes (`#[Temperature]`, `#[MaxTokens]`, `#[MaxSteps]`, `#[TopP]`) — read by laravel/ai
6. Provider default

### Strict schemas: `->strictSchema()`

Solaris sends the structure of the answer it wants with every call. Some providers treat it as a hint: OpenAI
leaves out nested lists or returns more items than allowed. With `->strictSchema()` they have to follow it.

```php
AiGenerateAction::make('import')->strictSchema();                            // also on AiFormAction and AiGenerator
SummaryPreset::make()->strictSchema();                                       // on a preset
'ai' => ['default_strict_schema' => true],                                   // everywhere
```

- It has effect with OpenAI, Azure, xAI, Mistral, Groq, OpenRouter and OpenAI-compatible providers. Others don't
  enforce it, but the two rules on null below apply to them too.
- **It is off by default**, because not every model supports it. OpenAI also refuses some schema keywords in
  strict mode; the call then fails, with the reason in the [failure log](#failure-logging).
- Strict mode has no optional fields, so the AI answers those with null when it has nothing for them, and Solaris
  leaves them out. Your code sees what it sees without it, except inside an `anyOf`: there a null stays.
- **On `->updateRecords()` the AI can't empty a nullable column in strict mode:** null means "no answer", and the
  column keeps its value. A comment in the [review](ai-generate-action.md#review-before-writing) can empty one that
  has a proposed value.
- It makes the structure right, not the content: a small model can still return an empty list.

### Provider options: `->providerOptions()`

For a setting of the provider's own API that Solaris has no method for:

```php
->providerOptions(['openai' => ['reasoning' => ['effort' => 'low']]])
```

- By laravel/ai driver name, so a failover never sends one provider's options to another. Another key throws.
  With several `openai-compatible` or `open-responses` connections, use the name of the connection.
- On `AiFormAction`, `AiGenerateAction` (both also take a closure) and `AiGenerator`. Plain values only.
- They are merged over what laravel/ai sends, unchecked, so they can break the request. Use the setters that exist
  (`->temperature()`, `->maxTokens()`, …) where there is one, and don't build them from user input: they can
  replace the model or the tools.
- They are readable in the payload of a queued job: no secrets. Those belong in the provider's config.

## Transcription Defaults

Defaults for the transcription step in `DictationFieldAction` — separate from the AI-processing provider.

```php
'transcription' => [
    'default_provider' => null,
    'default_model' => null,
    'default_timeout' => null, // seconds
    'enable_rich_editor_toolbar_btn' => false, // dictation button on every RichEditor toolbar
],
```

`enable_rich_editor_toolbar_btn` adds the dictation button to every `RichEditor` toolbar (plugin setter: `enableRichEditorToolbarButton()`); see [Dictation](dictation.md).

Actions can override these with `->transcriptionProvider()` and `->transcriptionTimeout()`:

```php
DictationFieldAction::make('voice')
    ->transcriptionProvider('openai', 'whisper-1')  // transcription provider
    ->transcriptionTimeout(30)                       // transcription timeout
    ->provider('anthropic')                          // AI processing provider
    ->timeout(120)                                   // AI processing timeout
```

## Image Generation Defaults

Defaults for `ImageGenerationAction`. When `null`, the `laravel/ai` default for images (`config('ai.default_for_images')`) is used. Only providers that implement `ImageProvider` are supported: OpenAI, Gemini, xAI.

```php
'image_generation' => [
    'default_provider' => null,
    'default_model' => null,
    'default_timeout' => null,
    'default_size' => null,           // '1:1', '3:2', '2:3'
    'default_quality' => null,        // 'low', 'medium', 'high'
    'default_disk' => null,           // Storage disk (null = default filesystem disk)
    'default_directory' => 'ai-images',
    'default_visibility' => null,     // 'public' or null
],
```

The `disk`, `directory`, and `visibility` settings apply when the target field is not a `FileUpload` component (e.g. `TextInput`); the action's `->disk()`, `->directory()` and `->visibility()` override them. For `FileUpload` and `SpatieMediaLibraryFileUpload`, both the config and the action setters are ignored: the image is stored as a Livewire temporary upload and the component's own disk/directory configuration is used on save.

## Failure Logging

Inline batch runs (`AiGenerateAction` and `AiGenerator`) log a failure manifest (identifier, reason, source row) through `Log::warning()` whenever rows fail, independent of the completion handlers. On by default.

A queued run writes one entry when it ends, also when it was preparing a review: the run, the action, how many records failed, and the different errors with their exception class and message. The rows themselves are in `solaris_batch_problems`.

**AI errors Solaris has no text for.** A user who gets the general "Something went wrong" because Solaris doesn't know the error is noted here too, as `no user-facing reason for {exception class}`.

**Missing credits and a wrong API key** always go to `report()`, once per run, also with this log off: the user is told to contact an administrator.

```php
'failure_logging' => [
    'enabled' => (bool) env('FILAMENT_SOLARIS_FAILURE_LOGGING', true),
    'channel' => null, // null = default Laravel log channel
],
```

## Batch Tracking

Run persistence, completion handling and live updates of batch runs. See [AiGenerateAction › Run tracking & events](ai-generate-action.md#run-tracking--events) and [AiGenerator](ai-generator.md) for what each does; the sections below cover the queue, retries, results and staged rows.

```php
'batch_tracking' => [
    'enabled' => (bool) env('FILAMENT_SOLARIS_BATCH_TRACKING', false), // persist inline runs too (queued runs always track)
    'database' => [
        'tables' => ['runs' => 'solaris_batch_runs', 'problems' => 'solaris_batch_problems', /* results, staged_records */],
        'pruning' => ['after_days' => null, 'staged_after_days' => null, 'chunk' => 500], // solaris:prune-batches
    ],
    'completion' => [
        'handlers' => [NotifyOnBatchCompletion::class], // BatchCompletionHandler classes, run in order
        'notify' => true,          // the default handler's notification
        'failure_report' => true,  // CSV / XLSX download links on the completion notification
    ],
    'live_updates' => [
        'poll_interval' => '3s',   // ->liveBatchUpdates() polling
        'broadcast' => null,       // null = auto (on when a broadcaster is configured)
    ],
    // review, queue, results, retries: see below
],
```

## Queue

Where queued runs go. A run option or the action's `->queue()` / `->queueConnection()` wins over these.

```php
'batch_tracking' => [
    'queue' => [
        'name' => null,             // queue for the batch, its jobs and the finalizer; null = app default
        'connection' => null,       // queue connection; null = app default
        'throttle_window' => 1440,  // minutes a throttled job may be retried
    ],
],
```

See [AiGenerator](ai-generator.md#queue-connection-and-throttle) for throttling.

## Retries

The upper bound for any single wait between retries (a backoff value or a provider's `Retry-After`). Retries themselves are enabled per run: see [AiGenerator: Retries](ai-generator.md#retries).

```php
'batch_tracking' => [
    'retries' => [
        'max_wait' => 60,  // seconds
    ],
],
```

## Batch results

Collected results ([AiGenerator: Collected results](ai-generator.md#collected-results--collectresults)) live in their own table, created by one of the package migrations (alongside the runs and problems tables):

```bash
php artisan vendor:publish --tag="filament-solaris-migrations"
php artisan migrate
```

```php
'batch_tracking' => [
    'database' => [
        'tables' => [
            'results' => 'solaris_batch_results',  // alongside 'runs' and 'problems'
        ],
    ],
    'results' => [
        'summary_limit' => 100,  // max results on BatchSummary::$results (and passed to a completion message)
    ],
],
```

## Staged rows

The rows of a run awaiting review ([`AiGenerateAction::withPreview()`](ai-generate-action.md#review-before-writing), or [`AiGenerator::stageInline()`](ai-generator.md#review-before-writing)) live in their own table, created by the `create_solaris_staged_records_table` package migration. The runs table also gains a `conversation_id` column for the review's refine turns.

```php
'batch_tracking' => [
    'database' => [
        'tables' => [
            'staged_records' => 'solaris_staged_records',  // alongside 'runs', 'problems' and 'results'
        ],
        'pruning' => [
            'after_days' => null,         // Completed / Failed / Discarded runs, by finished_at
            'staged_after_days' => null,  // Staged runs, and interrupted ones with review files, by last activity; null = never pruned
        ],
    ],
],
```

Staged rows are deleted when a review is approved or discarded. A run whose review was abandoned stays `Staged`, with its rows and the user-input form values it was started with, until it is pruned. `solaris:prune-batches --staged-days=N` (or `staged_after_days`) deletes `Staged` runs with no activity (a comment, an exclusion, a refine turn) for N days; their staged rows cascade. It is opt-in like `--days`, and independent of it. Set a window if you use `->withPreview()`. `Discarded` runs are pruned with `--days`, like `Completed` and `Failed` runs. See [Pruning old runs](ai-generate-action.md#pruning-old-runs).

**Upgrading from 0.4.x:** publish the package migrations again and run the three new ones, `add_conversation_id_to_solaris_batch_runs_table`, `create_solaris_staged_records_table` and `add_is_error_to_solaris_batch_problems_table`:

```bash
php artisan vendor:publish --tag="filament-solaris-migrations"
php artisan migrate
```

The review's refine turns also store their conversation in laravel/ai's conversation tables (`php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"`; laravel/ai has no tag for its migrations, so this also publishes its config and stubs when you don't have them yet).

**Staged field metadata.** A staged row keeps its per-field metadata ([`->fieldMetadata()`](ai-generator.md#field-metadata)) in a `metadata` column, added by the `add_metadata_to_solaris_staged_records_table` package migration (fresh installs get it from `create_solaris_staged_records_table`). When upgrading, publish the migrations and run the new one:

```bash
php artisan vendor:publish --tag="filament-solaris-migrations"
php artisan migrate
```

Without it, staging a run with field metadata fails on the unknown column.

**Hand edits.** A staged row lists the fields a reviewer [edited by hand](ai-generate-action.md#editing-rows-by-hand) in an `edited_fields` column, and the edits themselves (who, when, old → new) in an `edits` column next to the sent `comments`. Both are added by the `add_edited_fields_to_solaris_staged_records_table` package migration (fresh installs get them from `create_solaris_staged_records_table`). When upgrading, publish the migrations and run the new one:

```bash
php artisan vendor:publish --tag="filament-solaris-migrations"
php artisan migrate
```

Without it, saving a hand edit fails on the unknown column.

**Conversation tables published under laravel/ai 0.x:** laravel/ai 1.x changed their schema and ships no upgrade migration, so the first **Submit review** fails with `Unknown column 'participant_type'`. In 1.x, `agent_conversations` and `agent_conversation_messages` replace `user_id` with a polymorphic `participant_type` + `participant_id`, and the messages table replaces `tool_calls` / `tool_results` with `steps` (longtext, `'[]'` for old rows) and `status` (`'completed'` for old rows). Write a migration that renames `user_id` to `participant_id` (nullable), adds `participant_type` (your user model's morph class for existing rows), adds `steps` and `status`, drops `tool_calls` / `tool_results`, and recreates the indexes from laravel/ai's current migration (`vendor/laravel/ai/database/migrations`). If the old conversations don't matter, dropping both tables and running laravel/ai's migration is simpler.

An abandoned review also keeps its [files](#review-files) until it is pruned.

The same window prunes a `Processing` or `Staging` run that has review files and no activity for N days: its process or worker was killed while it staged or approved. Each finished queue job counts as activity, so choose a window longer than your jobs may wait in the queue.

Without review files, runs in progress are never pruned by either window. A run that gets stuck in `Staging` (a worker killed hard before the batch finished, a queue nobody works) then stays there for good, and the Reviews index and its review page keep polling while it is listed: delete such runs yourself with `$run->delete()` (their staged rows cascade), or end them with `$run->markCompleted(BatchRunStatus::Failed)` so `--days` prunes them. Don't delete them with a bulk query: that leaves their [files](#review-files) on the disk. See [AiGenerator › Queued staging and approve](ai-generator.md#queued-staging-and-approve).

## Review files

A reviewed run ([`->withPreview()`](ai-generate-action.md#review-before-writing), `stageInline()`, `stageQueued()`) keeps one copy of its uploaded files on a disk, so the reviewer sees them beside the rows. Use a private disk that all web servers and queue workers share. On more than one server that means a disk such as S3, not `local`.

```php
'batch_tracking' => [
    'review' => [
        'files' => [
            'disk' => env('FILAMENT_SOLARIS_REVIEW_DISK', 'local'),
            'directory' => 'solaris-reviews',  // not empty, no ".."
        ],
    ],
],
```

If you published the config before 0.6.0, add the `files` block yourself. Without it the defaults apply and `FILAMENT_SOLARIS_REVIEW_DISK` is ignored.

Each run has its own folder, `{directory}/{run id}`. It is deleted when the review is approved or discarded, when preparing it fails or finds nothing, and when the run is pruned or deleted with `$run->delete()`. An abandoned review keeps its files, so set `batch_tracking.database.pruning.staged_after_days` or schedule `solaris:prune-batches --staged-days=N`.

A failed delete is reported and does not stop the approve or discard. Pruning keeps such a run, warns, and tries again the next time.

See [Security › Files of a reviewed run](security.md#files-of-a-reviewed-run) for who can open the files.

## Review pages

Two plugin pages review staged runs outside the action's overlay: a **Reviews** index of the runs you may review, and a **review page** per run. They are off by default; enable them per panel:

```php
$panel->plugin(
    FilamentSolarisPlugin::make()
        ->reviews()                                   // call it before the plugin is added to the panel
        ->reviewsNavigationGroup('AI')
        ->reviewsNavigationLabel('Checks')            // default: "Reviews" (translated)
        ->reviewsNavigationSort(5)
        ->reviewsNavigationVisible(fn () => auth()->user()->isEditor())
);
```

- **Call `->reviews()` on the plugin before `$panel->plugin(...)` gets it** (as above, in one chain). Filament registers the plugin's pages, and builds the panel's routes from them, when the plugin is added.
- `reviewsNavigationGroup()` (string, enum or closure), `reviewsNavigationLabel()` (string or closure) and `reviewsNavigationSort()` style the navigation item; its icon is `navigation.reviews` under [Icons](#icons). `reviewsNavigationVisible(false)` (or a closure) hides only the navigation item: the pages stay reachable, for example from the "ready for review" notification.
- The plugin's [visibility gate](#per-panel-configuration-plugin) (`->visible()` / `->disabled()`) also closes both pages. A guest gets a 403. The "ready for review" link is built in the queue worker, where the gate is not evaluated (it may depend on the request): a recipient the gate shuts out gets a 403 from that link. Resume, which runs in a request, checks the gate (see below).
- The routes are `filament.{panel}.pages.solaris-reviews` (index, `/solaris-reviews`) and `filament.{panel}.pages.solaris-reviews.review` (`/solaris-reviews/{run}`).

**The Reviews index** lists, newest first, the runs you may review: runs being prepared on the queue ("Preparing…"), runs awaiting review ("Awaiting review") and approved runs still being written on the queue ("Writing…"), with the action, who started it, when, and the ready and failed rows. Each row opens the review page.

- Candidates are your own runs plus runs whose meta names a configurator; each is then checked against the run's access policy and tenant (its configurator's `canReview()`, see [AiGenerator › Who may review](ai-generator.md#who-may-review-canreview)). A run whose check throws (a faulty configurator, a config that no longer resolves) is reported and left out, so one bad run does not break the index. Runs the page cannot rebuild (closures without a configurator, a blocker) are left out: they are reviewed in the action's overlay.
- Each of the two candidate queries checks at most the 500 most recent runs per request (`Reviews::$candidateLimit`); when one is cut off, a note above the table says so. Every candidate decrypts its config and asks the configurator once per request.
- The table polls (every 10 seconds) only while a listed run is preparing or writing.

**The review page** shows the run by its state: preparing (polls every 5 seconds until the run is ready), the review itself (the same component as the overlay: comments, exclusions, refine, approve, discard), writing after a queued approve (polls, with the progress), completed (counts, problems, failure report), failed (read-only: the failure, its problems and the CSV / XLSX failure report; nothing can be approved), and closed. The problems of a completed or failed run are a table: **#** numbers each problem as the review table numbered its row (a record key for an `Update` run), with the row's input, its kind (Failed, Discarded, Hook error; tabs when there is more than one kind), and the reason; click a row for the full reason and input. The search covers the input and the reasons shown. Colleagues may see the problems, so a reason recorded from a caught exception (flagged `is_error` where it is recorded: write, AI call, attachments, job and hook errors) is shown as "An error occurred while processing this row." unless `app.debug` is on; AI failure reasons are shown as written. The same goes for a staged row's reason in the review (status tooltip, row modal). The CSV / XLSX failure report keeps every reason as recorded, so the page offers it to the run's user only; colleagues do not get the links. A run the page cannot rebuild shows "Continue it from the action that started it". The page is bound to the run and to the user who opened it; access is checked on every request (403), a missing or never-staged run is a 404.

Approve runs the way the run was staged: an inline-staged run is written inline, a queued-staged run on the queue, where the completion notification goes to the run's user and to whoever approved it. See [AiGenerator › Queued staging and approve](ai-generator.md#queued-staging-and-approve).

### Ready notifications and their link

```php
'batch_tracking' => [
    'review' => [
        'notify' => true,  // tell the stager when a queued review is ready (or failed to prepare)
    ],
],
```

`batch_tracking.review.notify` (default `true`) switches the "ready for review" and "preparing failed" database notifications of queued staging. It is independent of `batch_tracking.completion.notify`, which keeps switching the completion notification of the approve.

The ready notification links to the review page. The URL comes from `StagedRunReviewUrl`: by default the plugin's review page on a panel that has `->reviews()` (the current panel first, then the first one the run's user may access), worked out in the queue worker too. Register your own resolver to link elsewhere, from a service provider so it also runs in the worker:

```php
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;

StagedRunReviewUrl::resolveUsing(fn (SolarisBatchRun $run): ?string => route('reviews.show', $run));
```

A resolver that returns `null` gives no link; one that throws is reported and gives no link. `resolveUsing(null)` removes your resolver and goes back to the plugin page. A run no panel can show (no panel with `->reviews()`, or a run the page cannot rebuild) gets no link.

The same URL drives **Resume** in an action's unfinished-reviews step: it goes to the review page when the page can rebuild the run and a review page URL resolves (a custom resolver returning `null` keeps the overlay). Without a custom resolver, Resume only picks a panel the signed-in user may open: one whose plugin `->visible()` gate is open and, for a `FilamentUser`, whose `canAccessPanel()` allows them; with none it keeps the overlay. A custom resolver is used as it is: its own access rules apply.

### Tenancy

A run is bound to the Filament tenant it was staged in (stored with its encrypted config):

- On a panel with tenancy, the index lists only the current tenant's runs, and the page, refine, approve and discard refuse a run of another tenant (404 on the page).
- On a panel without tenancy, only runs staged without a tenant are reviewable.
- A run staged by a command or a job has no Filament tenant, so it can only be reviewed on a panel without tenancy. There is no headless way to set a tenant yet.
- The default notification link puts the run's own tenant in the URL, also from the worker. If you use your own resolver on tenant panels, it must build the tenant URL itself (the worker has no current tenant).

The headless API (`refine()`, `commit()`, `discard()`) does not check the tenant.

## Per-Preset Provider Overrides

Route specific preset types to different providers, models, and timeouts. Useful for sending cheap tasks (classification) to cheaper/faster models while using capable models for complex tasks (generation).

```php
'preset_providers' => [
    \Statikbe\FilamentSolaris\Prompts\Presets\ClassificationPreset::class => [
        'provider' => 'openai',
        'model' => 'gpt-4o-mini',
        'timeout' => 30,        // fast model, short timeout
        'temperature' => 0.0,   // deterministic for classification
        'max_tokens' => 256,    // classifications are short
    ],
    \Statikbe\FilamentSolaris\Prompts\Presets\SummaryPreset::class => [
        'provider' => ['openai' => 'gpt-4o', 'anthropic'], // failover
        'timeout' => 120,
        'temperature' => 0.5,
        'top_p' => 0.95,
    ],
],
```

All keys are optional: `provider`, `model`, `timeout`, `temperature`, `max_tokens`, `max_steps`, `top_p`, `strict_schema`. Each is overridden by the matching action-level setter (`->provider()`, `->timeout()`, `->temperature()`, etc.) or by a preset-level setter on the preset object.

## Per-Panel Configuration (Plugin)

For apps with multiple Filament panels — typically an admin panel plus customer/partner panels — register `FilamentSolarisPlugin` on each panel to override the global defaults. Every setting in `config/filament-solaris.php` that's worth varying per audience is exposed as a fluent setter:

```php
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;

// app/Providers/Filament/AdminPanelProvider.php
$panel->plugin(
    FilamentSolarisPlugin::make()
        ->defaultProvider('anthropic', 'claude-sonnet-4-5')
        ->defaultTemperature(0.3)
        ->defaultMaxTokens(4096)
        ->locales(['en', 'nl', 'fr'])
        ->promptLogging(true)
);

// app/Providers/Filament/CustomerPanelProvider.php
$panel->plugin(
    FilamentSolarisPlugin::make()
        ->defaultProvider('google', 'gemini-2.5-flash')   // cheaper for end-user features
        ->defaultMaxTokens(1024)                           // tighter token budget
        ->defaultImageDisk('public')
        ->visible(fn () => auth()->user()?->plan === 'pro') // hide AI for free-tier users
);
```

Available setters (every Tier-1/2 config key has one):

- **Provider/model/timeout:** `defaultProvider()`, `defaultModel()`, `defaultTimeout()`
- **Queue:** `queue()`, `queueConnection()` (default queue and connection of queued runs)
- **Text-gen options:** `defaultTemperature()`, `defaultMaxTokens()`, `defaultMaxSteps()`, `defaultTopP()`, `defaultStrictSchema()`
- **Transcription:** `defaultTranscriptionProvider()`, `defaultTranscriptionModel()`, `defaultTranscriptionTimeout()`, `enableRichEditorToolbarButton()`
- **Image generation:** `defaultImageProvider()`, `defaultImageModel()`, `defaultImageTimeout()`, `defaultImageSize()`, `defaultImageQuality()`, `defaultImageDisk()`, `defaultImageDirectory()`, `defaultImageVisibility()`
- **Option matching:** `optionFuzzyMatching()`, `optionFuzzyThreshold()`, `optionFuzzyMinLength()`
- **Logging:** `promptLogging()`, `promptLoggingChannel()`
- **Locales:** `locales()`
- **Tone:** `defaultTone()`
- **Preset overrides:** `presetProvider()` (single, repeatable) and `presetProviders()` (bulk merge)
- **Visibility gate:** `visible(bool|Closure)` and `disabled()`
- **Review pages:** `reviews()`, `reviewsNavigationGroup()`, `reviewsNavigationLabel()`, `reviewsNavigationSort()`, `reviewsNavigationVisible()` (see [Review pages](#review-pages))

Icons are not set per panel: see [Icons](#icons).

**Visibility gate (`->visible(...)` / `->disabled()`).** Set a single panel-wide predicate; Solaris registers `->hidden(...)` on every Solaris action with the negated check, so it hard-AND's with whatever the consuming action sets via its own `->visible(...)`. Users can't accidentally show an action on a disabled panel. The gate also closes the [review pages](#review-pages).

**preset_providers merge semantics.** `presetProvider()` overrides one entry from `config/filament-solaris.php` at a time; entries you don't override stay live. `presetProviders([...])` merges with any prior `presetProvider()` calls on the same plugin.

**Outside a panel context** (queued jobs, CLI commands, non-panel Livewire components) Solaris falls through to `config/filament-solaris.php` — the plugin only applies when `Filament::getCurrentPanel()` returns a panel that registered it.
