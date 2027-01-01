# AiGenerateAction

[← Back to README](../README.md)

`AiGenerateAction` is a form-agnostic AI action that generates structured data and hands it straight to your own handler — no target fields, no form wiring required. Where `AiFormAction` reads source fields and writes AI output back into form fields, `AiGenerateAction` lets you define the output shape yourself and do whatever you like with the result: seed database records, build a taxonomy, gather structured info from a prompt, or run any batch operation.

## When to use which action

| | `AiFormAction` | `AiGenerateAction` |
|---|---|---|
| Reads source fields from a form | Yes | No |
| Writes back into form fields | Yes | No |
| Output schema | Auto-derived from target Filament components | You define it (`->outputSchema()`) or derive it from a model (`->forModel()`) |
| Handler | — (framework writes the fields) | Required (`->handleUsing()`) |
| Typical use | Summarize, classify, translate, fill fields | Seed records, build taxonomies, gather structured data |

## Custom Schema

Define the output shape with `->outputSchema()`. The closure receives a schema builder `$s` and must return an associative array of field names to `Type` definitions.

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

AiGenerateAction::make('build-taxonomy')
    ->prompt(fn ($record) => "Generate a category taxonomy for {$record->topic}.")
    ->outputSchema(fn ($s) => [
        'taxonomy' => $s->array()->items($s->object([
            'name' => $s->string(),
            'slug' => $s->string(),
        ])),
    ])
    ->handleUsing(fn (array $data) => /* build records from $data['taxonomy'] */);
```

`->outputSchema()` and `->forModel()` are mutually exclusive — providing both throws the generator's `InvalidArgumentException` (`AiGenerator: ->forModel() and ->schema() both define the response schema; use one.`) when the action runs.

## Model-Derived Schema (seeding)

Use `->forModel()` to derive the output schema automatically from an Eloquent model's database columns. The action introspects the table, honours `$fillable`/`$guarded`, and maps column types to JSON schema types. In `forModel` mode, without `->sourceRecords()`, the action runs a from-scratch batch run (`->count()` rows) and the `->handleUsing()` handler receives every generated row at once as `RowResult[]` (as `$rows`, or `$data`): read each row's values from `$row->output`. A class handler must implement `ChunkHandler`. (For the common "just persist them" case, prefer the `->createRecords()` terminal below, which writes for you.)

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

AiGenerateAction::make('seed-categories')
    ->prompt('Generate realistic blog categories.')
    ->forModel(Category::class)
    ->count(20)
    ->only(['name', 'slug', 'description'])
    ->handleUsing(fn (array $rows) => Category::query()->insert(
        array_map(fn (RowResult $row) => $row->output, $rows),
    ));
```

Because it is a batch run, the handler call behaves like a [`Handle::bulk()`](ai-generator.md#send-results-to-your-code-handleusing--handlebulk) destination:

- `RowResult::$output` is sanitized by `->sanitize()` / `->sanitizeField()`.
- The batch completion notification is shown after the run ("Processed N records."). Set its title with `->completionMessage()`, or turn it off with `->onCompletion([])`.
- A handler that throws marks the rows failed (`handler error: …`): they show up in the completion summary and the failure report, and the exception is `report()`ed once (after the handler's tries).
- `->retries()`, `->handlerTries()` / `->handlerBackoff()`, `->collectResults()` and `->completionMessage()` apply.
- Rows the AI reports in `failed[]` go to the summary and the failure report, not to the handler. When no rows are generated, the handler is not called.
- `->count()` must resolve to 1 or more.

> **Custom-schema single-call output is raw.** `->sanitize()` / `->sanitizeField()` apply on the write-back paths (`->createRecords()` / `->updateRecords()`), to the `forModel()` handler above and to per-row / per-chunk handlers (`RowResult::$output` arrives already sanitized, see [Per-row handlers](#per-row-handlers--handleusing---handlechunkusing-with--sourcerecords)). The single call is a custom `->outputSchema()` without `->sourceRecords()`: its `->handleUsing()` closure always receives the model's output untouched — so it can keep the original answer (e.g. as an audit record) — and must sanitize whatever it renders or stores as HTML itself.

### `forModel` options

| Method | Description |
|---|---|
| `->count(int $n)` | Ask the AI to generate `$n` records. A closure resolving below 1 throws, so put `->minValue(1)` on a user-input field that feeds it. |
| `->extract(bool\|Closure $condition = true)` | Read every record in the input (an attachment, or text in the prompt) instead of generating `->count()` new ones. |
| `->only(array $columns)` | Include only these columns in the schema. |
| `->except(array $columns)` | Exclude these columns from the schema. |

### What `forModel` introspects

- Column list from the model's table, on the model's own database connection.
- Fills only columns permitted by `$fillable` / `$guarded`.
- Auto-excludes the primary key, `created_at`, `updated_at`, `deleted_at`.
- Maps DB types to JSON schema types: strings → `string`, integers → `integer`, booleans → `boolean`, decimals/floats → `number`, everything else → `string`.
- Nullable columns become optional schema fields.
- Casts on the model further refine the type (e.g. a `boolean` cast on an integer column yields a `boolean` schema field).
- Backed-enum casts (e.g. `$casts['status'] = StatusEnum::class`) become typed `enum` constraints — string-backed enums produce a `string` field constrained to the case values; int-backed produce an `integer` field with the integer case values. Unit (non-backed) enums fall through to the plain mapped type (no `->value` to enumerate). MySQL `enum(…)` columns without a cast stay deferred (see below).

### Per-column overrides

Two setters refine the `forModel`-generated schema per column. Both no-op silently for columns not in the resolved schema (consistent with `targetHint()` on `AiFormAction`).

```php
AiGenerateAction::make('seed-articles')
    ->forModel(Article::class)
    ->count(10)
    ->columnEnum('status', ['draft', 'review', 'published'])    // constrains values
    ->columnHint('title', 'title-case, 50-60 characters, no clickbait')
    ->columnHint('summary', 'one sentence, max 160 chars')
    ->createRecords();
```

- `->columnEnum()` overrides cast-detected enums if both apply.
- `->columnHint()` sets the column's JSON-schema `description` — the model uses it as guidance.

### Deferred for future versions

The following will be added gradually:

- `json` / `jsonb` column handling.
- `maxLength` from string column definitions.
- Foreign key / relationship resolution.
- Casts-only (DB-less) inference.
- Validation-rule constraints (e.g. `min`/`max` from `HasValidation`).
- Dependency injection in the `->outputSchema()` closure.

## Record Write-back & Enrichment

Beyond the basic seed-from-scratch pattern, `AiGenerateAction` can iterate over a set of source rows, make one AI call per row, and write the result directly into the database — no `->handleUsing()` needed. Two terminal methods replace the handler: `->createRecords()` and `->updateRecords()`.

### Operations matrix

| | no `->sourceRecords()` | with `->sourceRecords()` |
|---|---|---|
| `->createRecords()` | **Seed** — generate N records from scratch | **Import** — transform rows into model records |
| `->updateRecords()` | invalid — throws (nothing to update, see below) | **Enrich** — update existing models in place |

**Mutual exclusivity:** exactly one of `->handleUsing()`, `->handleChunkUsing()`, `->createRecords()`, or `->updateRecords()` is required. Providing more than one, or none, throws a `RuntimeException` at call time.

**`->forModel()` is required** for both terminal methods — the schema is always model-derived. Without it the generator throws an `InvalidArgumentException` (`AiGenerator: ->resultsTo(Create::records() | Update::records()) requires ->forModel().`).

**`->updateRecords()` requires `->sourceRecords()`** — there is nothing to update without a source of existing models. Without it the generator throws an `InvalidArgumentException` (`AiGenerator: ->resultsTo(Update::records()) needs ->inputRows(Rows::from(...)); without source rows there is nothing to update.`).

### Seed from scratch

The simplest variant: no source rows, just a count. The AI generates `$n` records from scratch and `Model::create()` is called for each one.

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

AiGenerateAction::make('seed-categories')
    ->forModel(Category::class)
    ->count(20)
    ->createRecords();
```

Compared with a `forModel()` `->handleUsing()` handler that inserts the rows itself, `->createRecords()` gives per-record `create()` semantics (model events fire, casts are applied), write hooks and per-row failure handling.

### Import: transform rows into model records

Pass a source of raw rows (from a spreadsheet, an external API, a CSV, …) and the AI normalises each one into the model's shape, then `Model::create()` is called per row.

```php
AiGenerateAction::make('import-prospects')
    ->prompt('Parse this contact into a sales prospect. Split full name; normalize email/phone; infer company from email domain.')
    ->forModel(Prospect::class)
    ->sourceRecords($rowsFromExcel)
    ->createRecords();
```

### Enrich: per-record AI update of existing models

Provide a source of existing Eloquent models. The AI is called once per model with the row's attributes in context; `$row->update($aiOutput)` is called with the response.

```php
AiGenerateAction::make('enrich-articles')
    ->prompt('Write a concise SEO meta description for this article: 150-160 chars, leads with the main topic.')
    ->forModel(Article::class)
    ->sourceRecords(fn ($livewire) => $livewire->getSelectedTableRecords())
    ->columnHint('meta_description', '150-160 chars, conversational, no clickbait')
    ->updateRecords();
```

### `->sourceRecords()` source types

`->sourceRecords()` accepts:

- **`Builder`** — executed lazily via `->get()` before iteration begins.
- **`Collection` / `EloquentCollection`** — iterated as-is.
- **`array<Model>` or `array<array>`** — raw attribute arrays are supported for `->createRecords()`; `->updateRecords()` requires Model instances (needs `getKey()` for write-back).
- **`Closure`** — resolved via Filament's `evaluate()` with DI: `$record` (the action's host), `$livewire`, `$get`, and any other standard Filament injected arguments. The Closure must return one of the types above.

### `->promptContextColumns()`

By default, every non-excluded column of each row is injected into the prompt as part of the `## Records` context block (all batch rows as a JSON array). Whitelist specific columns to limit what the AI sees — useful for privacy (omit PII not needed for the task) and token cost (drop large HTML body columns when only metadata matters):

```php
AiGenerateAction::make('enrich-articles')
    ->forModel(Article::class)
    ->sourceRecords(Article::all())
    ->promptContextColumns(['title', 'author', 'published_at'])  // exclude 'body', 'raw_html', etc.
    ->columnHint('meta_description', '150-160 chars')
    ->updateRecords();
```

When `->promptContextColumns()` is not called, the full row (minus the primary key and auto-timestamps) is included.

A row that has **none** of the context columns is not sent: it fails before the AI call with `none of the prompt context columns (title, author, published_at) are in this row` (see [the guard](ai-generator.md#rows-without-any-context-column)).

### Prompt closure `$rows` injection

When `->prompt()` receives a `Closure`, it is called **once per batch** with the batch's rows injected as `$rows` (an `array<int, array<string, mixed>>`). `$rows` is the **same filtered view the AI receives** in the `## Records` block — `->promptContextColumns()` whitelisting and auto-exclusions apply, and the synthetic identifier key is omitted — so echoing `$rows` into your prompt can't leak columns you deliberately withheld. Filament's standard named arguments (`$record`, `$livewire`, `$get`, …) are unchanged — `$record` refers to the action's host, while `$rows` is the current batch of iteration items:

```php
AiGenerateAction::make('personalise-subject-lines')
    ->forModel(EmailCampaign::class)
    ->sourceRecords(EmailCampaign::where('subject', null)->get())
    ->prompt(fn (array $rows) => 'Write compelling email subject lines for ' . count($rows) . ' campaigns. Segments: ' . implode(', ', array_column($rows, 'segment')) . '.')
    ->updateRecords();
```

> **Note:** Always declare `$rows`. `$row` (singular) is not injected: a closure that declares it fails with Filament's `BindingResolutionException` (`… but [$row] was unresolvable.`).

### Partial-failure handling

Each batch is wrapped in its own `try/catch`. If the AI call for a batch still fails after its retries, every row of that batch is recorded as a failure with the error message as reason; if a write-back fails, that row is recorded as a failure (`write error: …`; a [`RowRejected`](ai-generator.md#rejecting-a-row) thrown by a model observer fails it with its own reason instead). Neither is `report()`ed (a failed AI call still dispatches `SolarisResponseFailed`). The loop continues with the next batch.

In `forModel` mode the schema unconditionally includes a `failed: [{identifier, reason}]` array. The AI can report individual row failures within a batch (e.g. a record it could not process) by populating that array. Failures from AI-reported errors, silent drops (input rows the AI never echoed), hallucinated identifiers' rows, write errors, and whole-batch AI errors are all aggregated into a `FailedRecord[]` list. Each `FailedRecord` carries:

- `->identifier` — the input row's `_index` (createRecords) or primary key (updateRecords).
- `->reason` — a short failure reason.
- `->input` — the originating source row (array or Eloquent model) when it can be recovered, so you can retry or report it. `null` only for AI-reported failures with no matching input (e.g. single-call createRecords parsing).

Failures are surfaced two ways, layered for different audiences:

1. **Logged** (dev) — the full manifest is written via `Log::warning(...)` whenever any row fails, so failures are never silently dropped, independent of which completion handlers are registered. Toggle with `failure_logging.enabled` (default `true`, or the `FILAMENT_SOLARIS_FAILURE_LOGGING` env var) and route to a dedicated log with `failure_logging.channel`.
   A queued run logs one entry with the different errors, not every row (see [Failure Logging](configuration.md#failure-logging)).
2. **Completion handlers** (app + user) — see the next section. The default handler turns the run into a user-facing summary notification; register your own to take ownership.

> **`report()` vs the manifest.** Expected per-row outcomes — AI-reported failures, silent drops, write errors, whole-batch AI errors, and hallucinated/duplicate identifiers — are aggregated into the failure manifest (the gated `Log::warning` above) and never `report()`ed per row, so a large job with many bad rows won't flood your error tracker (Sentry/Flare). `report()` is reserved for genuine **exceptions** worth a stack trace: a failed single-call AI call (shown as an error notification) or a throwing handler. A per-row or per-chunk handler, or a `forModel()` from-scratch handler, that still throws after its tries is `report()`ed once per failed call (once per chunk for a chunk handler) and its rows are recorded as failed (`handler error: …`); a retry that succeeds reports nothing. A throwing custom-`->outputSchema()` single-call `->handleUsing()` handler is `report()`ed too. Write errors (`->createRecords()` / `->updateRecords()`) are not `report()`ed. (A throwing completion handler is also `report()`ed but never aborts the run — see below.)

### Write hooks: `->afterWritten()` / `->afterChunkWritten()`

With `->createRecords()` / `->updateRecords()` you can act on what was written:

```php
AiGenerateAction::make('import')
    ->forModel(Proposal::class)
    ->createRecords()
    ->afterWritten(fn (WrittenRecord $record) => $record->model->decisions()->create([...]))  // per row
    ->afterChunkWritten(fn (array $written) => Cache::forget('proposals'));                   // per AI call
```

Same signatures, `WrittenRecord` and hook-error behaviour as on the
[`Create` / `Update` destinations](ai-generator.md#act-on-what-was-written-afterwritten--afterchunkwritten).
With `->queued()` pass a class implementing `AfterWritten` / `AfterChunkWritten` (closures cannot be
serialised). Without `->createRecords()` / `->updateRecords()` they throw a `RuntimeException` at
execution. Hook errors count in `BatchSummary::$hookErrors` and appear in the failure report.

On the action, hook class validation (and the one-hook-per-kind rule) happens when the action runs, not at the setter; setting the same hook twice on the action keeps the last one.

### Fixed attributes: `->fixedAttributes()`

Values you set on every created record, such as the foreign key of the record the action is mounted
on. It takes an array or a closure and needs `->createRecords()`.

```php
AiGenerateAction::make('importTasks')
    ->forModel(Task::class)
    ->only(['title', 'due_date'])
    ->createRecords()
    ->fixedAttributes(fn (Project $record): array => ['project_id' => $record->getKey()]);
```

- **The AI is not asked for them.** Their columns are left out of the response schema, also without
  `->only()`, and also on a refine turn. The review does not show them.
- **Your value wins** over anything the AI returns, and is not sanitized.
- **Saved even when not `$fillable`.** The AI's values still respect `$fillable` / `$guarded`.
- **Checked before the AI call:** every key must be a column of the model's table. Values are plain
  values (strings, numbers, booleans, null, arrays of these), backed enums and dates. For a model,
  pass its key.
- **Worked out once**, when the run starts. A closure gets Filament's injection and `$userInput`. A
  queued run and an approved review write those values.

A value the database refuses (a project deleted meanwhile) fails the row with `write error: …`. See
[Import under a parent record](recipes.md#import-under-a-parent-record) for a whole example.

### Run data: `->runData()`

Data for your own code: the id of the word list an import belongs to, say. The AI never sees it. Use
it for that instead of user input, which is part of the prompt.

```php
AiGenerateAction::make('importWords')
    ->forModel(DictationWord::class)
    ->only(['text', 'answer'])
    ->runData(fn (DictationWordList $record): array => ['word_list_id' => $record->getKey()])
    ->handleUsing(AddWords::class);   // reads $row->runData['word_list_id']
```

- Takes an array or a closure. A closure gets Filament's injection and `$userInput`.
- **Read it** from `RowResult::$runData` (handlers), `WrittenRecord::$runData` (write hooks) and
  `BatchSummary::$runData` (completion handlers and the completion message), also on a queue worker
  and after a review.
- **Worked out once**, when the run starts, and stored with it. A refine or an approve uses the stored
  value: on the review page there is no `$record`.
- **Plain values only:** strings, numbers, booleans, null and arrays of these. For a model, pass its
  key.
- **Never** in a prompt, the prompt log, a usage event or the review. Prompt closures don't get it.
- It is stored readable: put ids in it, no secrets (see [Security](security.md#run-data)).

It needs `->forModel()` or `->sourceRecords()`: a custom `->outputSchema()` single call hands its
data straight to your handler closure.

### Field labels: `->fieldLabels()`

The [review](#review-before-writing) makes a heading from each field's name (`due_on` → "Due On"). Give it
your own words instead:

```php
->fieldLabels(['text' => __('teacher.word'), 'answer' => __('teacher.answer')])
```

- Works with `->forModel()` and with a custom schema. A field without a label keeps its heading.
- Used in the table, the row window (the source row too, for the same field name), the edit form and the
  history. The CSV / XLSX failure report keeps the real names, and the AI never sees the labels.
- Takes an array or a closure with Filament's injection and `$userInput`. It is worked out once, when the
  run starts: a reviewer sees the labels in the language of whoever started it.

`AiFormAction` needs no labels: it uses those of the form fields.

### Field metadata: `->fieldMetadata()`

Ask for metadata beside every field of every generated row — where a value came from, how sure
the AI is — on sourced runs (`->sourceRecords()`) and from-scratch runs (`->count()`), inline,
queued and in a review:

```php
AiGenerateAction::make('importUsers')
    ->forModel(User::class)
    ->sourceRecords(fn () => $lines)
    ->createRecords()
    ->fieldMetadata()                                         // no argument: EvidenceMetadata
    ->fieldMetadataInstructions(fn (array $userInput) => '…') // optional, overrides the preset's
    ->afterWritten(StoreFieldEvidence::class);                // receives WrittenRecord->metadata
```

- `->fieldMetadata()` takes the same values as on [`AiFormAction`](ai-form-action.md#per-field-metadata):
  no argument (evidence), a preset, your own `FieldMetadata`, or a closure — evaluated with
  Filament injection and `$userInput` — returning the keys, a preset or null. `null` turns it off.
- `->fieldMetadataInstructions()` takes a string or a closure (`$userInput` injected).
- `->fieldMetadataBadge()` takes a closure, as on `AiFormAction`. It is stored but not used yet:
  the review builds its badges from the metadata class's own `badge()` (the review page has no
  action to ask), see [Field metadata in the review](#field-metadata-in-the-review).
- Values are unwrapped before they are sanitized and written; handlers get
  `RowResult->metadata`, write hooks `WrittenRecord->metadata`. A required field without a value
  fails its row (`incomplete answer: missing …`). The rules — schema, queue, keeping the
  metadata — are those of the [generator](ai-generator.md#field-metadata).
- With `->queued()` a closure that returns an array of keys cannot reach the worker (a
  `RuntimeException`); one that returns a preset or your class can. A
  [`->reviewUsing()` configurator](#configurators--reviewusing) can restore a closure metadata.
- A single call with `->outputSchema()` (no rows) is not wrapped: the handler gets the raw response.

On `->updateRecords()`, a nullable column the AI has nothing for keeps its value: with metadata it has to answer
every field, so null means "no answer" there. A comment in the review can still empty a proposed value.

### Completion handlers

When a run finishes — **inline or queued, identically** — it invokes one or more `BatchCompletionHandler`s. Each receives a `BatchSummary` (a serializable value object: `actionName`, `runId`, `succeeded`, `failed`, `discarded`, `status`, `queued`, `userInput`, `hookErrors`, `results`, `resultsTruncated`, `message`, [`runData`](#run-data--rundata), plus `total()` and `run()`).

```php
use Statikbe\FilamentSolaris\Support\Batch\BatchCompletionHandler;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;

class NotifyTeam implements BatchCompletionHandler
{
    public function handle(BatchSummary $summary): void
    {
        if ($summary->failed > 0) {
            // failure DETAIL lives in solaris_batch_problems (see Run tracking) —
            // query it by $summary->runId when you need per-row reasons/inputs.
            SlackAlert::send("{$summary->succeeded}/{$summary->total()} ok, {$summary->failed} failed");
        }
    }
}
```

Register per action — one class or an ordered list (they run in order):

```php
AiGenerateAction::make('enrich')
    ->forModel(Article::class)
    ->sourceRecords(fn () => Article::needsEnrichment()->get())
    ->updateRecords()
    ->onCompletion(NotifyTeam::class);
    // or compose: ->onCompletion([NotifyOnBatchCompletion::class, NotifyTeam::class])
```

Resolution: per-action `->onCompletion()` → config `batch_tracking.completion.handlers` → the framework default `[NotifyOnBatchCompletion::class]`. **`->onCompletion()` replaces the default**, so include `NotifyOnBatchCompletion::class` in the list to keep the built-in notification alongside your own.

Key points:

- **Class strings, not closures** — so the handler list serializes onto the queue. (For inline-only ad-hoc logic, a handler class is still required; this is the one place the closure ergonomics of the old `->onPartialFailure()` were traded for queue-safety.)
- **Failure detail requires a persisted run.** `BatchSummary` carries counts, not the `FailedRecord[]` (a 10k-row queued job must not hold them in memory). Handlers needing per-row reasons/inputs query `solaris_batch_problems` by `runId`, which means enabling `->trackBatchRuns()` (queued runs always track).
- **A throwing handler never aborts the run** — it's `report()`ed and the remaining handlers still run.

**The default handler — `NotifyOnBatchCompletion`** — sends a summary notification, severity by outcome:
- all succeeded → success `"Processed N records."`
- some rows failed → warning `"Processed N records, M failed."`
- run failed (cancelled / job-level failure) → danger.

**Why it failed** is below the title of the last two, in the user's words and translated. Exception messages are never shown; they are in the [failure log](configuration.md#failure-logging) and the failure report.

| Cause | Text |
|---|---|
| Rate limit, overloaded provider, timeout, no connection | What happened, and to try again |
| Missing credits, wrong API key | "The AI service isn't available. Contact your administrator." |
| `RowRejected`, or the AI's own reason for a row | As written |
| The AI skipped a row or left fields out | "The AI didn't return a complete answer. Please try again." |
| Anything else, such as a write or handler error | "Something went wrong. Please try again, or contact your administrator." |
| Several of these | "Rows failed for different reasons." |

Your own handler reads the same text from `$summary->failureReason` (`null` when nothing failed). It is plain text and can hold the AI's own words: escape it in HTML. Change the texts in the published translations, under `failure_reasons` and `notifications`.

Delivery adapts to the path: **inline** flashes a session toast; **queued** (no session on the worker) sends a Filament **database** notification to the run's initiating user, falling back to a log line if no notifiable resolves. Disable it entirely with `batch_tracking.completion.notify => false`.

### Per-row handlers: `->handleUsing()` / `->handleChunkUsing()` with `->sourceRecords()`

Without `->sourceRecords()`, `->handleUsing()` is the handler described under
[Handler Contract](#handler-contract). With `->sourceRecords()` it runs
**once per generated row** and receives a `RowResult`; `->handleChunkUsing()` runs once per AI call
with every matched row of that call. Instead of writing to a model, your code decides what to store.

```php
AiGenerateAction::make('check')
    ->outputSchema(fn ($s) => ['plausible' => $s->boolean()->required(), 'reason' => $s->string()->required()])
    ->sourceRecords(fn () => Reading::query())
    ->batchSize(20)
    ->handleUsing(fn (array $output, RowResult $result) => Finding::create($output + ['key' => $result->key]))
    // or per AI call:
    // ->handleChunkUsing(fn (array $rows, array $userInput) => Finding::insert(array_column($rows, 'output')))
    // or a class, which also runs with ->queued():
    // ->handleUsing(StoreFinding::class)
```

A per-row Closure can take `$result` (the `RowResult`), `$output`, `$source`, `$attachments`,
`$userInput`, or any parameter typed `RowResult`, plus Filament's usual injections. A chunk Closure
takes `$rows` and `$userInput`. A class-string must implement `RowHandler` / `ChunkHandler`
and is the only kind `->queued()` accepts. `->handleChunkUsing()` needs `->sourceRecords()`, and a
class-string `->handleUsing()` needs it too, or `->forModel()` (then it must be a `ChunkHandler`).

What a `RowResult` holds, handler errors becoming failed rows, and run-wide failure identifiers
are those of [`Handle` destinations](ai-generator.md#send-results-to-your-code-handleusing--handlebulk).
To reject a row with a reason a reviewer may read, throw `RowRejected::because('…')` from the
handler (or from a model observer with `->createRecords()` / `->updateRecords()`): see
[Rejecting a row](ai-generator.md#rejecting-a-row).
A custom `->outputSchema()` works in batched mode. The handler setters are mutually exclusive with
`->createRecords()` / `->updateRecords()`.

### One call per row: `->onePerCall()` / `->rowAttachments()`

`->onePerCall()` makes each source row its own AI call, with its own files. It requires
`->sourceRecords()` and works with `->createRecords()`, `->updateRecords()`, `->handleUsing()` /
`->handleChunkUsing()`, inline and `->queued()`. `->rowAttachments()` returns the files for one row.

```php
AiGenerateAction::make('proposeBookings')
    ->outputSchema(fn ($s) => [/* proposal fields */])
    ->userInput(UserInput::make()->fields([FileUpload::make('invoices')->multiple()->disk('local')->directory('invoices')]))
    ->sourceRecords(fn (array $userInput) => collect($userInput['invoices'])->map(fn ($path) => ['path' => $path]))
    ->onePerCall()
    ->rowAttachments(fn (array $source, array $userInput) => [Document::fromStorage($source['path'], disk: 'local')])
    ->handleUsing(CreateProposal::class)
    ->queued();
```

- `->rowAttachments(Closure)` is evaluated with Filament DI per row, with `$source` (the source row,
  as in `RowResult::$source`) and `$userInput` (`$row` is not injected: declare `$source`). It runs inline just before the call, or at dispatch when queued, so files
  must be disk-backed or base64 when queued.
- `->onePerCall()` accepts `bool|Closure`; a closure is evaluated with `$userInput` (e.g. a
  checkbox in the modal). When it resolves false the run is batched as usual and
  `->rowAttachments()` is ignored; the `->batchSize()` exclusivity applies only when it resolves
  true.
- Prompt, schema, failure reasons (`attachments error:` / `AI call error:`), identifiers and queued
  behaviour are those of [one call per row](ai-generator.md#one-call-per-row-onepercall). The
  closures receive `$rows` with the one row.

Mistakes throw a `RuntimeException`:

- `AiGenerateAction ->onePerCall() and ->batchSize() are mutually exclusive.`
- `AiGenerateAction ->onePerCall() needs ->sourceRecords().`
- `AiGenerateAction ->rowAttachments() needs ->onePerCall().`

### Retries: `->retries()`, `->handlerTries()`, `->handlerBackoff()`

Retry a failed step in place instead of losing the row (see [AiGenerator: Retries](ai-generator.md#retries) for the rules, the wait and the worker timeouts). Off by default.

They apply to **batch runs**: the records loop (`->sourceRecords()`) and a from-scratch `->createRecords()` run, inline and `->queued()`; a `forModel()` from-scratch handler, inline and `->queued()`; and the per-row / per-chunk handlers. The custom-schema single call (`->outputSchema()` without `->sourceRecords()` and without a write terminal) is **not** retried.

```php
AiGenerateAction::make('importProposals')
    ->forModel(Proposal::class)
    ->sourceRecords(fn () => $rows)
    ->retries(3, backoff: [5, 30, 120])   // AI calls: 3 retries; inline and ->queued()
    ->handleUsing(CreateProposal::class)
    ->handlerTries(3)                     // handler: 3 attempts per row
    ->handlerBackoff([10, 60]);
```

- `->retries(int|Closure $times, int|array $backoff = [5, 30, 120])` retries each failed AI call (retryable errors only: rate limited, overloaded, connection). It works with every destination, and a Closure receives `$userInput`.
- `->handlerTries()` and `->handlerBackoff()` configure the per-row / per-chunk handler (`->handleUsing()` / `->handleChunkUsing()`). They are ignored when the action has no handler.
- The setters validate at once: `retries(<0)`, `handlerTries(<1)`, a negative backoff value or an empty backoff list throws an `InvalidArgumentException`. A `retries()` Closure is checked when the action runs.
- A handler exception implementing `Contracts\NotRetryable` is never retried. For a custom `retryWhen` rule, use `Handle` on an `AiGenerator`.
- Each wait is capped by `batch_tracking.retries.max_wait` (default 60 seconds). On the queue, order the timeouts `retry_after` (queue connection) > worker `--timeout` > the job's worst case: about `retries × max_wait + (retries + 1) × provider timeout × number of providers` for the AI call, plus `rows × (handlerTries − 1) × max_wait` for a per-row handler on a batched chunk. The defaults (`retries(3)`, `[5, 30, 120]` capped at 60) sleep up to 95 seconds, so Laravel's default `--timeout=60` is too short. Details in [AiGenerator: Retries](ai-generator.md#retries).

### Collected results and a completion message: `->collectResults()`, `->completionMessage()`

See [AiGenerator: Collected results](ai-generator.md#collected-results--collectresults) for what is stored and how `Handle::bulk()` returns are spread.

```php
AiGenerateAction::make('importProposals')
    ->forModel(Proposal::class)
    ->sourceRecords(fn () => $rows)
    ->handleUsing(CreateProposal::class)   // returns the created Proposal
    ->collectResults()
    ->completionMessage(fn (BatchSummary $summary, array $results) => "{$summary->succeeded} proposals created")
    ->queued();
```

- `->collectResults(bool $collect = true)` applies to `->createRecords()` / `->updateRecords()`, the per-row / per-chunk handlers and the `forModel()` from-scratch handler. It is ignored on the custom-`->outputSchema()` single call. Results are stored in the `solaris_batch_results` table (one of the package migrations).
- `->completionMessage(class-string<CompletionMessage>|Closure $message)` sets the completion notification title, for example "8 proposals created" instead of "8 succeeded". The Closure is evaluated with Filament injection (`$summary`, `$results`, `$userInput`) and works inline only: a `->queued()` action with a Closure fails at run time with the generator's `RuntimeException`, so use a class there. A class-string is validated at the setter (`InvalidArgumentException`).
- The message replaces the whole title, also for a run with failures (danger colour), where the default reads "The batch run failed — X of Y records were not processed.". Check `$summary->failed` / `$summary->status` and mention failures in your message when they matter, or return `null` to keep the default for that outcome. See [AiGenerator: Completion message](ai-generator.md#completion-message--completionmessage).
- A `Stringable` is cast to a string. Returning `null`, `''` or another non-string keeps the default title; a throw is reported and the default is used.

### Large imports — `->queued()`

For more than ~50 rows, running AI calls synchronously in a web request exceeds timeouts and blocks the UI. `->queued()` flips the records loop onto the queue: the request returns immediately after dispatching a `Bus::batch` of per-chunk jobs, each making one AI call on a worker.

```php
AiGenerateAction::make('enrichProducts')
    ->forModel(Product::class)
    ->prompt(fn (array $rows) => 'Write an SEO meta description for each product below.')
    ->sourceRecords(fn () => Product::whereNull('meta_description'))
    ->batchSize(20)
    ->queued()        // ← dispatch instead of running inline
    ->updateRecords();
```

What happens on `->queued()`:

1. **In the request:** the source is resolved and chunked, each chunk's prompt is pre-rendered (your `->prompt(fn ($rows) => …)` closure runs here, where it has the live rows + `$userInput`), and a serializable config snapshot is captured. A `Bus::batch` of `ProcessChunkJob`s is dispatched, and the user gets a "processing in the background" notification.
2. **On the worker:** each job rebuilds the agent from the config (no closures), makes its AI call synchronously, reconciles the response to its chunk, writes rows, and persists per-chunk outcomes.
3. **On completion:** a `FinalizeRun` job marks the run finished and fires `SolarisBatchCompleted`. (Per-row failures are persisted throughout — see [Run tracking & events](#run-tracking--events).)

**Requirements & limits:**

- Your queue must support **batching** — `->queued()` uses `Bus::batch`, which needs Laravel's `job_batches` table (`php artisan queue:batches-table` if it isn't already in your migrations) and a batch-capable queue connection. The package ships no migration for this; it's the standard Laravel batch requirement.
- Requires a write terminal (`->forModel()` with `->createRecords()`/`->updateRecords()`), or a class handler: `->handleUsing(Class::class)` / `->handleChunkUsing(Class::class)` with `->sourceRecords()` (a custom `->outputSchema()` is fine there), or `->handleUsing(Class::class)` with `->forModel()` and no source rows (the class implements `ChunkHandler` and gets every generated row in one job). A closure handler, closure sanitizer or closure write hook cannot cross the serialization boundary, so `->queued()` with one throws, unless the action has a [`->reviewUsing()` configurator](#configurators--reviewusing) that restores it on the worker. A closure handler without source rows then queues only with a plain `->queued()`: with `->queued(fn () => ...)` it always runs inline. The action has no `->tools()` setter: tools come from a configurator's `configure()`, which also gives them to the worker.
- Queued mode **always persists a run** (the run row is how per-chunk outcomes are aggregated across jobs), regardless of `->trackBatchRuns()`.
- **Job retries:** each un-throttled `ProcessChunkJob` runs with `tries = 1`; a throttled one instead gets a retry window for its rate-limit releases (a real exception still fails it at once, see [throttle](ai-generator.md#queue-connection-and-throttle)). `createRecords` is **not** idempotent — a retried chunk would re-create rows — so job-level retries are off by default (retrying a failed AI call or handler *in place* is safe: see [Retries](#retries--retries--handlertries--handlerbackoff)). `updateRecords` (update-by-primary-key) is naturally retry-safe.
- **Source serialization:** `updateRecords` rows travel as their primary key and are re-fetched fresh on the worker (so the write hits current DB state; a row deleted mid-run becomes a recorded failure). Array/`createRecords` rows travel as plain-array snapshots.
- **Attachments** are first-class on the queue (both the chunked loop and the single-call path below). They're resolved in-request and serialized into the jobs, so they must be **disk-backed** (`Storage`), base64, or remote — a `local-*` filesystem path isn't reachable from a worker and is rejected at dispatch.

**Queue, connection and throttle.** `->queue('imports')`, `->queueConnection('redis')` and `->throttle(10, key: 'openai')` (each also takes a closure for queue/connection/perMinute) apply to the chunk jobs and the finalizer. Resolution: action, then panel plugin (`->queue()` / `->queueConnection()`), then `batch_tracking.queue.*` config, then the app default. The throttle is a shared rate limit per `key` across all runs (use the same `perMinute` for a shared key), skipped on the `sync` connection; throttled jobs use a retry window (`batch_tracking.queue.throttle_window`, minutes, default 1440, stretched to cover a large run) and are spread over minutes at dispatch and a job that already started writing is never re-run (it fails with `Solaris job interrupted after writing started; not re-run to avoid duplicate writes.`). The cache store must be shared by all workers. Job-level failures are recorded per row as `job failed: <message>`. Run-level attachments are copied into each job, so prefer disk-backed files for large runs. Full details in [AiGenerator](ai-generator.md#queue-connection-and-throttle).

#### Generate from an attachment (e.g. import a PDF of products)

With **no `->sourceRecords()`**, a queued action becomes a single-call import: one job reads the attachment and creates every record it extracts.

```php
AiGenerateAction::make('importPriceList')
    ->forModel(Product::class)
    ->prompt('Extract every product (name, sku, price) from the attached PDF.')
    ->attachmentField('price_list')   // a disk-backed FileUpload field
    ->extract()                       // every record in the PDF, however many there are
    ->queued()
    ->createRecords();
```

Without `->extract()` the AI is asked for `->count()` new records, 1 by default, and may stop there. An input without any records ends with "No records were found." See [Extract records](ai-generator.md#extract-records) for what counts as nothing found and what fails.

The number of rows is unknown until the model answers, so the run's `total` stays `null` until it completes.

**Under a parent record.** An import often belongs to something. `->runData()` and
`->fixedAttributes()` link it without the AI knowing:

```php
AiGenerateAction::make('importWords')
    ->userInput(UserInput::make()->fields([FileUpload::make('photo')->storeFiles(false)->required()]))
    ->attachmentFromUserInput('photo')
    ->forModel(DictationWord::class)
    ->only(['text', 'answer'])
    ->prompt('Read every printed word on the page.')
    ->extract()
    ->queued()
    ->withPreview()
    ->runData(fn (DictationWordList $record): array => ['word_list_id' => $record->getKey()])
    ->handleUsing(AddReviewedWords::class);
```

The handler reads the list's id from the run data:

```php
use Statikbe\FilamentSolaris\Support\Batch\ChunkHandler;

class AddReviewedWords implements ChunkHandler
{
    public function handle(array $rows): mixed
    {
        $list = DictationWordList::findOrFail($rows[0]->runData['word_list_id']);

        foreach ($rows as $row) {
            $list->words()->firstOrCreate(['text' => $row->output['text']], $row->output);
        }

        return null;
    }
}
```

When the handler only has to set the foreign key, use `->createRecords()` with
[`->fixedAttributes()`](#fixed-attributes--fixedattributes) and drop the handler.

> **Headless `execute()`:** an action with **no attachment channel** (no `->attachmentField()` / `->attachmentFromUserInput()` / `->attachments()`) can be `->execute()`'d outside a Livewire request — e.g. from a queued job or console command. If you do configure attachments, `execute()` still needs a mounted Livewire host to read the form fields.

### Testing batched runs

Use `AiGenerateAction::fakeEach([...])` to queue a separate canned response per batch call. In `forModel` mode each entry must be an array with `records` and `failed` keys. If the action makes more calls than responses were provided, the extra call fails like a provider error (its rows fail), and the test fails when the fake is reset (use `WithAiGenerateActionFake`).

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

// forModel mode: each entry is a {records, failed} array
AiGenerateAction::fakeEach([
    [
        'records' => [
            ['meta_description' => 'First article SEO description.'],
            ['meta_description' => 'Second article SEO description.'],
        ],
        'failed' => [],
    ],
]);

// … trigger the action (one batch of 2 rows) …

AiGenerateAction::assertCalledTimes(1);
```

Use `AiGenerateAction::assertCalledWithBatch(Closure)` to check the rows a call sent; it passes when the callback returns `true` for at least one call:

```php
AiGenerateAction::assertCalledWithBatch(fn (array $rows): bool => count($rows) === 2);
```

Use `AiGenerateAction::assertHandledWith()` to inspect the value a handler Closure received last. For a per-row `->handleUsing()` that is the last `RowResult`:

```php
AiGenerateAction::assertHandledWith(function (RowResult $result) {
    expect($result->output['meta_description'])->toStartWith('Second');
});
```

---

## Handler Contract

`->handleUsing()` is **required** when not using `->createRecords()` or `->updateRecords()`. Without `->sourceRecords()`, what it receives depends on the schema source:

- **Custom schema** (`->outputSchema()`) → `array $data` — the raw decoded AI response (your schema's shape), unsanitized. This is the single call: one AI call, no batch run. The handler is fully responsible for its own success feedback (notifications, redirects, etc.). If it throws, the action `report()`s the exception and shows a generic error notification to the user.
- **Model-derived** (`->forModel()`) → `array $rows` (also injected as `$data`) — a `RowResult[]`, one per generated row; read the values from `$row->output`. The synthetic identifier key is already stripped. This runs as a from-scratch batch run: sanitized output, the batch completion notification, and failed rows instead of an error notification when the handler throws (the exception is `report()`ed once; see [Model-Derived Schema](#model-derived-schema-seeding)). A class handler must implement `ChunkHandler`, and can also run [`->queued()`](#large-imports---queued).

The closure also receives `$userInput` (see [User Input](#user-input)) and Filament's standard dependency injection — `$record`, `$livewire`, `$get`, `$operation`, and the rest.

```php
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;

->handleUsing(function (array $rows) {
    Category::query()->insert(array_map(fn (RowResult $row) => $row->output, $rows));
})
->completionMessage(fn (BatchSummary $summary) => "Seeded {$summary->succeeded} categories!")
```

## Prompt

`->prompt()` accepts a string, a Blade `View`, or a `Closure`. Closures receive Filament's dependency injection — `$record`, `$livewire`, `$get`, etc. — so you can build the instruction from the current record or page state:

```php
->prompt('Generate realistic blog categories with name, slug, and description.')

->prompt(fn ($record) => "Generate a taxonomy for the topic: {$record->topic}.")

->prompt(view('prompts.taxonomy-generation'))
```

### Presets

A [preset](presets.md) gives the instruction instead of `->prompt()`; the last one set wins:

```php
AiGenerateAction::make('summarize')
    ->forModel(Article::class)->only(['summary'])
    ->sourceRecords(fn () => Article::whereNull('summary')->get())
    ->preset(SummaryPreset::make()->maxWords(60)->language('nl'))
    ->updateRecords();
```

- Solaris adds the records, the user input and the answer rules, and says that the instruction is for each record
  separately: "at most 60 words" is not the total.
- The preset becomes text once per run, when it starts. A closure on it (`->context(fn () => …)`) runs then.
- Unlike on a form, a preset doesn't ask for an answer in the app's language: your data would depend on who clicks. Set
  `->language()` on the preset.
- Its provider and generation options apply as well, see [Provider, Model & Timeout](#provider-model--timeout).

## Validation

The action validates its configuration when it runs, before any AI call, and throws a `RuntimeException` if:

- Neither `->outputSchema()` nor `->forModel()` is provided.
- None of `->handleUsing()`, `->handleChunkUsing()`, `->createRecords()`, or `->updateRecords()` is set.
- More than one of `->handleUsing()`, `->handleChunkUsing()`, `->createRecords()`, `->updateRecords()` is set.
- A class-string `->handleUsing()` is used without `->sourceRecords()` and without `->forModel()` ("a custom-schema single call takes a Closure"), or on a `->forModel()` run without `->sourceRecords()` with a class that does not implement `ChunkHandler`.
- `->handleChunkUsing()` is used without `->sourceRecords()`.
- `->extract()` is combined with `->count()`, `->sourceRecords()` or `->outputSchema()`.
- `->count()` is combined with `->sourceRecords()`; `->rowAttachments()` is used without `->onePerCall()`; `->afterWritten()` / `->afterChunkWritten()` is used without `->createRecords()` / `->updateRecords()`.
- `->queued()` is set without `->sourceRecords()` on a custom `->outputSchema()` single call, or on a `->forModel()` closure handler without a `->reviewUsing()` configurator (use a class implementing `ChunkHandler`). A closure-gated `->queued(fn () => ...)` is never rejected for these two: it is ignored and the call runs inline, for a closure handler also with a configurator.
- `->fixedAttributes()` is used without `->createRecords()`.
- `->runData()` is used on a custom `->outputSchema()` single call.
- A `->runData()` or `->fixedAttributes()` closure does not return an array.

These come from the [`AiGenerator`](ai-generator.md#mistakes-that-throw) the action runs on, as an `InvalidArgumentException` with the generator's message (still before any AI call):

- `->runData()` or `->fixedAttributes()` holds a value of a type it does not take.
- A `->fixedAttributes()` key is not a column of the model's table.
- Both `->outputSchema()` and `->forModel()` are provided: `AiGenerator: ->forModel() and ->schema() both define the response schema; use one.`
- `->createRecords()` or `->updateRecords()` is used without `->forModel()`: `AiGenerator: ->resultsTo(Create::records() | Update::records()) requires ->forModel().`
- `->updateRecords()` is used without `->sourceRecords()`: `AiGenerator: ->resultsTo(Update::records()) needs ->inputRows(Rows::from(...)); without source rows there is nothing to update.`

`->conversational()` throws an `InvalidArgumentException` as soon as it is called (see the note under [Generation Options](#generation-options)). `->withPreview()` is accepted; on the single-call path, or combined with `->queued()` when the run cannot be rebuilt from its stored config (closures without `->reviewUsing()`), it throws an `InvalidArgumentException` when the action runs (see [Review before writing](#review-before-writing)).

## Provider, Model & Timeout

The provider and model resolve as on `AiFormAction`, preset included: action → preset → config `preset_providers` → config `ai.default_provider` / `ai.default_model` → `laravel/ai` default. The timeout: action → config `ai.default_timeout`.

```php
AiGenerateAction::make('seed-categories')
    ->prompt('Generate realistic blog categories.')
    ->forModel(Category::class)
    ->count(20)
    ->provider('anthropic', 'claude-sonnet-4-5-20250514')
    ->timeout(120)
    ->createRecords();
```

See [Configuration](configuration.md) for package-wide defaults.

## Batching

The records loop processes source rows in batches of N per AI call. Configure via `->batchSize($n)` (default `10`).

```php
AiGenerateAction::make('enrich-articles')
    ->forModel(Article::class)
    ->prompt(fn (array $rows) => 'Enrich these articles with category labels.')
    ->sourceRecords(fn () => Article::needsEnrichment()->get())
    ->batchSize(20)
    ->updateRecords();
```

- Default `batchSize` is `10`. Reduce it if your row data is large (avoid context-window overflow); increase it for smaller rows where AI-call overhead dominates.
- `->batchSize()` only applies when iterating a `->sourceRecords()` source. It has **no effect** on a seed-from-scratch (`forModel` + `->count()`) or single-call action — there, `->count()` is the knob (how many records to generate), while `->batchSize()` is rows-per-AI-call over an existing source. Don't reach for `batchSize` to control seed size.
- Closures receive `$rows` (`array<int, array<string, mixed>>`) — even at `batchSize=1`, you get a one-element array. `$row` (singular) is not injected: a closure that declares it fails with Filament's resolution error.
- With `->sourceRecords()`, `->handleUsing()` receives a `RowResult` per row and `->handleChunkUsing()` a `RowResult[]` per AI call (see [Per-row handlers](#per-row-handlers--handleusing---handlechunkusing-with--sourcerecords)).

### Auto-prompt boilerplate

In `forModel` mode the action auto-appends to your prompt:

```
## Records
[ each batch's input rows as a JSON array, with identifier echoed ]

## Instructions
For each record above, return an entry in `records` echoing the `id` (or `_index`) field unchanged with the processed fields.
For any record you cannot process, add an entry to `failed` with the `identifier` and a short `reason`.
```

The schema unconditionally includes a `failed: [{identifier, reason}]` array. Failures are aggregated and reported via the batch summary notification.

### Identifier conventions

- `updateRecords`: the model's primary key column (echoed unchanged).
- `createRecords + sourceRecords`: an injected `_index` integer (0..N-1 within each batch).
- Single-call `createRecords` (no source — e.g., textarea/CSV parsing): the LLM populates `identifier` freely from input context (line number, CSV row excerpt, etc.).

Identifiers are matched tolerantly (string/int coercion). An output row whose identifier matches no input row is logged and skipped as **hallucinated**; an identifier the AI echoes **twice** is logged and the repeat skipped as a **duplicate** — the first occurrence wins. Input rows the AI never echoes are counted as **silent drops** in the failure summary.

### Note on timeouts

`->timeout($seconds)` and `->maxSteps($n)` are per-AI-call, not per-action. At `batchSize=10`, a 60s timeout covers a batch of 10 rows, not one. Tune accordingly.

## Review before writing

A run writes its rows as it goes. For an import or an enrichment, a plausible but wrong row (the right VAT format, the wrong company) is written before anyone has seen it. `->withPreview()` stages the generated rows instead: nothing is written until the user has reviewed them, let the AI revise the ones they commented on, and approved.

```php
AiGenerateAction::make('importCompanies')
    ->forModel(Company::class)
    ->prompt('Normalise each company row: legal name, VAT number, country.')
    ->sourceRecords(fn (array $userInput) => parseCsv($userInput['csv']))
    ->batchSize(20)
    ->withPreview()           // stage the rows and open the review (page or overlay)
    // ->previewSlideOver()   // a slide-over instead of the full-screen modal
    ->createRecords();
```

### The flow

1. **Stage.** The action runs inline, exactly as it would without the preview: the same chunks, prompts, retries, sanitizers and one call per row. Every generated row, and every failed one with its reason, is stored as a staged row on a `Staged` run. No destination is called: nothing is created, updated or handed to your handler, and no completion handler or notification runs yet. When every row failed with an error (the AI provider refused every call: out of credits, a bad key, an outage), no overlay opens: the run is marked `Failed` and a notification tells the user why. When only some rows failed with an error, the review shows a callout above the table with their count and the first error: as recorded to the user who started the run, as a generic message to other reviewers (unless `app.debug` is on).
2. **Review.** The user is sent to the [review page](configuration.md#review-pages) when it can host the run, under the same conditions as **Resume** (see [Resuming an unfinished review](#resuming-an-unfinished-review)): it keeps the panel's navigation and gives the review a URL. Otherwise an overlay opens on the staged rows: a full-screen modal by default, a slide-over with `->previewSlideOver()`. Both show the rows in a table, with a column per schema field, the status, a marker for rows with a draft comment and one for rows changed in the last turn. Tabs above it — All, Ready, Failed, Commented, Excluded, each with an icon and the run's count — narrow the table; you can also search the generated values and page through the rows.
   - **Row:** click a row to see its input next to the generated values, the failure reason and the history (comments and hand edits). Add a comment there, [edit the values by hand](#editing-rows-by-hand), or exclude / include the row. **Previous** / **Next** step through the rows as the table shows them (its filter, search and sort, across pages; the heading reads "Row 3 · 1 of 2"), keeping a typed but not yet added comment as the row's draft. Exclude / include move on to the next row, and close the modal on the last one.
   - **Bulk:** select rows (select-all works across pages) to comment on all of them (the text is added to each row's draft on a new line), exclude, include, or clear their draft comments.
   - **Files:** the uploads and other files the run was generated from are shown with the rows (see [Files in the review](#files-in-the-review)).
3. **Submit review.** Sends the commented rows to the AI, with an optional general message, as one turn of the run's conversation. The AI returns the revised rows; the table shows the new values and marks the rows that changed. Repeat as often as needed. To give the same guidance to every row on a tab instead, use **Apply to all rows** (see [Applying guidance to all rows](#applying-guidance-to-all-rows)).
4. **Approve & write N rows** writes every ready, non-excluded row through the action's real destination (`->createRecords()`, `->updateRecords()` or your handler), inline. You get the usual summary, completion notification, collected results and failure report. Rows that are still failed are reported as failures; excluded rows are skipped and are not failures. **Discard** writes nothing. Either one deletes the staged rows and closes the overlay, unless the write fails: the run is then `Failed` and keeps the rows it did not write (each chunk's rows are deleted once written).

### Files in the review

A run with attachments shows them in a **Files** panel. On a wide screen it sits beside the table and stays in view while you scroll; on a narrow one it is above the table, collapsed. A button shows or hides it. The row window shows the same files under **Source**, in place of the source row of a run generated from scratch, or below its values; there they scroll in their own area, so the comment box and buttons stay in view.

| File | Shown as |
|---|---|
| JPEG, PNG, GIF, WebP, AVIF | the image; click for full size |
| PDF | the browser's viewer |
| audio | a player |
| anything else (HEIC, SVG, text, video, …) | name and a download link |
| remote file | name and a link (`http` / `https` only) |
| provider file | name only |
| no longer on the disk | name, with "No longer available" |

Images, PDFs and audio can also be downloaded. The links change every half hour, so an open PDF or playing audio then reloads at the next refresh of the review. Per-row files (`->rowAttachments()`) are not shown. With a local file (`Image::fromPath()`, …) among the attachments, the review shows none of them.

Set up the disk for these files: see [Configuration › Review files](configuration.md#review-files).

### Field metadata in the review

With [`->fieldMetadata()`](#field-metadata--fieldmetadata) the review shows what the AI said about
each value; the reviewer decides, no row is excluded automatically:

- **Table:** a small badge beside each generated value, from the metadata's `badge()` (for the
  presets the vocabulary's colour and label, e.g. *Derived*), with the `reasoning` as its tooltip
  when the preset asks for one (`EvidenceMetadata::make(reasoning: true)`).
- **Row modal:** the badge beside each field, and every metadata key under its value.
- **Needs attention tab**, after Ready: the rows, not excluded, with at least one field whose
  metadata `needsAttention()` — evidence *Derived*, confidence below *High* by default. Its
  badge counts them; Previous / Next follow it like any tab.

A refine turn sends the same wrapped schema; a revised row's metadata replaces the old one, an
untouched row keeps its own. Failed rows have none. A run without metadata looks as before. The
badges and the tab need a metadata class (a preset or your own): the review reads it from the
run's stored config, so a closure metadata shows nothing there.

Staged metadata needs the `add_metadata_to_solaris_staged_records_table` migration, see
[Configuration › Staged rows](configuration.md#staged-rows).

### Editing rows by hand

A name in the wrong order or a mistyped email is quicker to fix by typing the right value than by
another AI turn, and a failed row (`tom willems` without an email) can often be fixed by someone
who knows the answer. The row modal opens read-only: the source, the AI's proposed values with
their badges, the comment box and the history. The **Edit** button beside the Proposed heading
switches it into edit mode: the proposed values are replaced, in the same place, by inputs built
from the run's response schema, with **Save changes** and **Cancel edit** right under them. A failed
row opens read-only too; Edit is how you fix it. The modal's footer holds the review actions only
(Add comment and Exclude / Include on the left, Previous / Next on the right); close the modal with
its ✕.

| Schema type | Input |
|---|---|
| string | text input; a textarea for long text (a schema `maxLength` over 255, or a current value over 80 characters or with a line break) |
| number / integer | numeric input (an integer accepts whole numbers only) |
| boolean | toggle |
| enum, including a `->forModel()` backed-enum column | select of the allowed values |
| array / object | read-only |

A value the schema does not describe is shown read-only too. **Save changes** validates the values
against the schema (required fields, types, enum values, `maxLength` / `minimum`…), runs the run's
sanitizers on them, exactly as on the AI's values, and stores **only the fields you changed**;
saving without a change stores nothing. The modal stays open and goes back to the read-only view,
showing the new values with their *Edited* badges; neither the row's draft comment nor the comment
you are typing is touched. **Cancel edit** drops what you typed and goes back to the read-only view.
Previous / Next (and moving on after exclude / include) always open the next row read-only;
unsaved input is not kept. **Add comment** never validates the edit fields.

- **Failed rows** can be fixed by hand: when your values make the row complete (every required
  field has one), it becomes **Ready** and its failure reason moves to the history ("Fixed by
  hand"). A partial fix is saved, and the row stays Failed until it is complete; a failed row's
  required fields are marked but not enforced.
- **Edited badge:** an edited value shows a gray *Edited* badge (pencil icon) in the table and the
  row modal instead of its [metadata](#field-metadata-in-the-review) badge. Its AI metadata is
  dropped, so a row whose flagged fields you fixed leaves the Needs attention tab.
- **History:** every save adds an entry to the row's history, next to its comments: who, when,
  and per changed field the old and the new value. A row without history shows no History section.
- **Refine keeps hand edits:** a refine turn lists a row's hand-edited fields in `_edited` and
  tells the AI to keep them, and any value the AI returns for them is ignored (see below).
- **Approve** writes the values as stored: they are already sanitized.
- **Access:** whoever may review the run (see [Who can review](#who-can-review)), while it is in
  review, on the review page and in the overlay alike. Two reviewers saving the same row: the last
  save wins.

The review reads the schema and the sanitizers from the run's stored config, the same one the
review page rebuilds the run from. Closure sanitizers are not stored: with a
[configurator](#configurators--reviewusing) they are restored on save; without one the values are
no Edit button (a value must never be stored unsanitized); neither is there on a run
that is no longer in review. A run
whose config could not be stored offers no editing. Adding rows, undoing an edit, editing in the
table cells and editing lists or objects are not supported in this version.

Hand edits need the `add_edited_fields_to_solaris_staged_records_table` migration, see
[Configuration › Staged rows](configuration.md#staged-rows).

### Applying guidance to all rows

A pattern ("always write names as First Last", "leave the department out of the name") would
otherwise need a comment on every row. Write it in the message field and click **Apply to all
rows**, next to Submit review. It sends the message to every row the table shows — the current tab
**and** the search — except excluded rows; the button names them: "Apply to all 6 rows" on All,
"Apply to 2 rows on Failed" on another tab. It is disabled while the message is empty or no such row
is shown. A confirmation says how many rows go to the AI in how many calls ("This sends 6 rows to the
AI in 2 calls"; the calls follow the run's rows per call, as for any refine turn).

It is a normal refine turn, inline, in the run's conversation:

- The message is **each row's comment** (`_comment`); a row with a draft comment sends both, its
  draft first, then the message. The message is not sent again under `## Reviewer message`.
- [Hand-edited fields](#editing-rows-by-hand) stay as they are.
- Each row comes back as in any refine turn: revised rows become ready, rows the AI fails get its
  reason, unanswered rows are unchanged. The drafts of the rows sent move to their history; rows
  outside the tab or the search keep theirs.
- Each sent row's history entry holds the comment as sent and is marked **Sent to all rows**
  (`scope: all` in the `comments` entry).
- The message field is cleared when the turn went through, and kept when it failed.

Headless, the same turn is `AiGenerator::refineAll($run, $rowIds, $message, $options)`: row ids
of another run, of excluded rows, or that are no ids at all are ignored (the review's host passes
the ids the client sent through it), and a blank message or no row left is refused with a
`StagedRunException`.

### What a refine turn sends

Only rows with a draft comment that are not excluded are sent. Submit with no such row is refused with a hint ("Comment on rows, or select rows and comment on them, before submitting the review."); a general message alone is not enough.

The run's files go along, on the review page and in the overlay, so the AI corrects with them in view. They are sent with the first call of the conversation, and laravel/ai repeats them from the history, so they count as input tokens on every turn (see [AiGenerator › Files of a staged run](ai-generator.md#files-of-a-staged-run)).

The rows go in chunks of the staging call size: `->batchSize()` rows per call, one per call with `->onePerCall()`, all at once for a run generated from scratch. Each chunk is one exchange in the run's laravel/ai conversation. The system instructions are the action's prompt (and `## User context`), and the message holds the general message under `## Reviewer message`, then a `## Records` block with one object per row:

```json
{"_row": 42, "_input": {"name": "ACME nv"}, "name": "Acme", "vat": "BE0123456789", "_reason": "…", "_edited": ["vat"], "_comment": "Wrong company: this is Acme Belgium."}
```

- `_row` is the staged row's id; the AI echoes it back in `records` (or uses it as the `identifier` in `failed`).
- `_input` is the source row as the prompt showed it (left out for a run generated from scratch). The staging calls had no conversation, so this is how the AI knows what the row was generated from.
- `_reason` is only on a failed row: why the last attempt failed.
- `_edited` is only on a row with [hand edits](#editing-rows-by-hand): the fields the reviewer set. The instructions then tell the AI to keep their values.
- `_comment` is the reviewer's draft comment (with [Apply to all rows](#applying-guidance-to-all-rows): the message, after the draft if there is one).

A returned row is sanitized and merged over its current values (fields the AI leaves out are kept, and so are hand-edited fields, whatever the AI returns for them), and becomes ready; a failed row whose answer still misses a required field stays failed (`incomplete answer: missing …`). A row in `failed` stays (or becomes) failed with the AI's reason. A row the AI does not answer is unchanged. In every case the comment moves to the row's history.

The conversation is stored by laravel/ai under the signed-in user, so run laravel/ai's conversation migrations (`php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"`; laravel/ai has no tag for its migrations, so this also publishes its config and stubs when you don't have them yet), as for [conversational refinement on `AiFormAction`](ai-form-action.md#conversational-refinement).

### Not supported in this version

`->withPreview()` on the single-call path (a custom `->outputSchema()` without `->sourceRecords()`) throws an `InvalidArgumentException` when the action runs, before any AI call or run row: there are no rows to review. `->forModel()` generating from scratch is fine.

`->withPreview()` also needs an application key (`app.key`): the overlay is bound to its run with an HMAC, and without a key the action throws a `RuntimeException` before staging.

### Queued previews

With `->queued()` as well, the rows are staged on the queue, and the review happens on the plugin's [review page](configuration.md#review-pages) instead of the overlay:

```php
AiGenerateAction::make('importCompanies')
    ->forModel(Company::class)
    ->prompt(fn (array $rows) => 'Normalise each company row: legal name, VAT number, country.')
    ->sourceRecords(fn (array $userInput) => parseCsv($userInput['csv']))
    ->batchSize(20)
    ->withPreview()
    ->queued()                               // static, or a closure deciding per run
    ->reviewUsing(CompanyImportReview::class) // restores the prompt closure for refines; lets the team review
    ->createRecords();
```

1. **Preparing.** Clicking the action dispatches the staging jobs (same queue, connection, throttle, retries, completion handlers, failure report and completion message as a plain `->queued()` run) and shows "Preparing your review in the background. You will be notified when it is ready." No overlay opens. On the `sync` queue the run is already staged when the action returns, so that message is skipped.
2. **Ready.** The user gets a database notification, "Your review is ready: N rows to review." (with the failed count when there are failures), linking to the review page. A staging that fails — including one where every row failed with an error — sends "Preparing the review failed" with [the reason](#completion-handlers) and the failure report instead. See [AiGenerator › Queued staging and approve](ai-generator.md#queued-staging-and-approve).
3. **Review** on the page, exactly as in the overlay: comments, exclusions, refine turns (always inline).
4. **Approve** writes on the queue: the page shows "Approved. The rows are being written; you will be notified when it is done." and polls until the run is done; the usual completion notification follows, to the user who staged the run and to the one who approved it (once when that is the same user). A queued-staged run resumed in the overlay (when no review page is available) is approved on the queue too, and the overlay closes with the same message.

The queue and the review page rebuild the generator from the run, not from the action. A closure (`->prompt(fn ...)` over rows, `->handleUsing(fn ...)`, a closure sanitizer or write hook) or local attachments therefore need a [configurator](ai-generator.md#configurators-reviewusing): without `->reviewUsing()` such a queued preview throws an `InvalidArgumentException` naming the parts and pointing to `->reviewUsing()`. The check happens **when the action runs** (a closure-gated `->queued()` is only known then), still before any run row or AI call. A prompt closure over the rows is rendered in the request for the staging calls; the configurator's prompt is only used for refines. Some things cannot be rebuilt at all: see [What can't be rebuilt](ai-generator.md#what-cant-be-rebuilt).

#### Configurators: `->reviewUsing()`

`->reviewUsing(class-string<StagedRunConfigurator>)` passes the configurator to the generator of every run of the action: inline and queued staging, the overlay's refine and approve, plain `->queued()` runs and inline runs. It does two things (see [AiGenerator › Configurators](ai-generator.md#configurators-reviewusing)):

- `configure()` restores the closures on the queue and on the review page, and is where the generator gets tools (the action has no `->tools()` setter). On a plain `->queued()` action this also means its tools reach the worker, and closure handlers, sanitizers and write hooks are accepted.
- `canReview()` decides who may review the action's runs on the review page and the Reviews index (colleagues, a team). Without it only the user who staged the run may.

An invalid class throws an `InvalidArgumentException` where `->reviewUsing()` is called.

### Who can review

- Without a configurator, only the user who staged the run can review it, refine it, approve it or discard it. Another signed-in user is refused ("This review belongs to another user."). With a `->reviewUsing()` configurator its `canReview()` decides on the review page; the overlay and the unfinished-reviews step stay the stager's own (see below), so colleagues review from the [Reviews index](configuration.md#review-pages).
- A guest cannot review: without a signed-in user the action throws a `RuntimeException` before staging, so no run is staged that nobody could open.
- The overlay is bound to the run, the action, the page class, the user that staged it and the record it belongs to: for a record action (a per-row table action, an action on a record page) the record it was clicked on, and on a relation manager the owner record (a header action under owner A is not owner B's). A request for another run, or from another action, page, record or owner, is ignored.

### Closing the overlay

The overlay cannot be closed by clicking outside it or pressing Escape; use Approve, Discard or the **Close** button at the bottom (it replaces the modal's ✕). While the run is still `Staged`, Close asks first: "This review isn't finished", with the run's ready and failed rows and its unsent draft comments, and three choices:

- **Keep for later** closes the overlay. Nothing is written and the run stays `Staged`, with its staged rows and draft comments, so you can resume it (see below).
- **Discard review** does what the overlay's Discard does: it deletes the staged rows, writes nothing and closes the overlay.
- **Back to review** closes the question only.

When the run is no longer in review (approved or discarded in another tab, say), Close just closes.

### Resuming an unfinished review

When you click the action and you have unfinished runs of **this action on this page**, a step comes first, before the action's form (or, for an action without a form, before anything is staged). It lists your unfinished reviews, newest first: when each was started and its rows (total, ready, failed). Five are shown; if there are more, a line says how many. Runs still being prepared on the queue (`Staging`) and approved runs still being written show a "Preparing…" or "Writing…" badge instead of the buttons. Only runs you may review are listed (a run whose configurator refuses you, or from another tenant, is not; nor is one whose configurator throws, which is reported).

- **Resume** opens that run as it was left: rows, draft comments and comment history. Resume goes to the [review page](configuration.md#review-pages), for inline-staged runs too, when the page can rebuild the run (its config is stored, it has no blocker, and any closures have a configurator) and a review page URL resolves on a panel you may open (its `->visible()` gate open, `canAccessPanel()` allowing you; a custom `StagedRunReviewUrl` resolver returning `null` keeps the overlay). Otherwise it opens the review overlay, also for a queued-staged run; its approve then still writes on the queue. The next Submit review continues the same laravel/ai conversation, so the AI still has the earlier turns. Resuming makes no AI call. If the action was changed since in a way that rules out a review (the single-call path, say), Resume throws like staging would.
- **Discard** discards that run (after a confirmation) and keeps the list open.
- **Start a new run anyway** goes on as usual: the action's form, or staging straight away when the action has no form. The unfinished runs stay as they are.

Closing the step closes the action. For a record action, the step lists only the runs staged on that same record (a run staged on one table row is not offered on another row), and on a relation manager only the runs staged under the same owner record. There is no step when you have no unfinished reviews of this action on this page, and none without `->withPreview()`. Only your own runs are listed, resumed or discarded: a run of another user, another action, another page (even with the same action name) or another record is never shown, and a resumed overlay is bound to its run, action, page, user and record like a fresh one.

### Storage and pruning

- A `->withPreview()` run is always tracked, whatever `->trackBatchRuns()` says: the staged rows belong to the run. Run the package migrations, including `create_solaris_staged_records_table` (see [Configuration](configuration.md#staged-rows)).
- The run keeps the action's user-input form values (`meta.userInput`) for its later refine and approve steps, until the run is pruned. [Uploads that aren't stored](#user-input) are kept as empty arrays.
- The run's uploads are stored once on the [review disk](configuration.md#review-files) and deleted when the review is approved or discarded.
- An abandoned `Staged` run (kept for later, never approved or discarded) stays, with its files, until it is pruned, and is offered for resuming until then. Prune them by last activity with `batch_tracking.database.pruning.staged_after_days` or `solaris:prune-batches --staged-days=N`; we recommend setting a window. See [Pruning old runs](#pruning-old-runs).

### Things to know

- Sanitizers run when a row is staged, when it is refined and when a reviewer saves a hand edit. Approve writes the staged values as stored, without sanitizing them again.
- Approve uses the [run data](#run-data--rundata) and [fixed attributes](#fixed-attributes--fixedattributes) the run started with. If the stored fixed attributes can't be read any more (a rotated app key, say), refine and approve throw: discard the review and start again. A run with fixed attributes whose config can't be stored is refused before the AI call.
- A refine turn sends the run's attachments with it, from the overlay too.
- On approve, the rows are written in chunks of the staging call size over the non-excluded rows, so the chunks a `->handleChunkUsing()` handler receives shift when rows are excluded.
- A model source row is fetched again on approve, so `->updateRecords()` writes to the current record; a row whose record was deleted meanwhile fails with `source record no longer exists`.
- Approve and discard are safe against a double click or a second tab: only the first one goes through.

For the headless API behind the overlay (`stageInline()`, `refine()`, `commit()`, `discard()`) and how to host the review component on your own page, see [AiGenerator › Review before writing](ai-generator.md#review-before-writing). For testing a review, see [Testing › Reviewing staged rows](testing.md#reviewing-staged-rows).

## Run tracking & events

Opt a records-loop run into persistence with `->trackBatchRuns()` (or globally via the `batch_tracking.enabled` config / `FILAMENT_SOLARIS_BATCH_TRACKING` env var). Default is **off** — small in-request runs stay zero-overhead. Run the package migrations first to create `solaris_batch_runs`, `solaris_batch_problems` and `solaris_batch_results`.

A tracked run writes a `SolarisBatchRun` row (`status`, `total` / `succeeded` / `failed` / `discarded`, the triggering `user_id` + Filament `page`), one `SolarisBatchProblem` per failed input row (`type: failure`) **and** per discarded output (`type: discard` — the AI's unmatched/duplicate records, kept for review), and fires `SolarisBatchStarted` / `SolarisBatchCompleted`. Failure surfacing (the manifest log + completion handlers) is described under [Partial-failure handling](#partial-failure-handling).

```php
AiGenerateAction::make('enrich-articles')
    ->forModel(Article::class)
    ->sourceRecords(fn () => Article::needsEnrichment()->get())
    ->batchSize(20)
    ->trackBatchRuns()
    ->updateRecords();
```

- `SolarisBatchRun` exposes `->problems()`, `->failures()`, and `->discards()` relations (the latter two scoped by `type`). `solaris_batch_problems.batch_run_id` has a cascading FK, so deleting a run removes its problems.
- Events carry ids and counts only (no row data, PII-conscious): `SolarisBatchStarted { runId, actionName, userId, page, total }` and `SolarisBatchCompleted { runId, actionName, succeeded, failed, discarded, status }`.

### Live progress (`->liveBatchUpdates()`)

Pair `->liveBatchUpdates()` with `->queued()` to reflect an in-flight run **on the action button**: while the current user has a `Processing` run of that action, the button is **disabled** (also prevents re-running it before it finishes), shows a **progress tooltip** ("Processing 40 / 100 — 2 failed"), and **self-polls** (`wire:poll`, interval `batch_tracking.live_updates.poll_interval`, default `3s`) so it re-enables when the run completes — at which point the completion notification fires. Infra-free (polling); no extra UI to place.

```php
AiGenerateAction::make('enrich')
    ->forModel(Article::class)
    ->sourceRecords(fn () => Article::needsEnrichment())
    ->queued()
    ->liveBatchUpdates()
    ->updateRecords();
```

**Broadcasting (optional, no infra required).** `SolarisBatchProgressed` / `SolarisBatchCompleted` are broadcast-ready on a **public** per-run channel `solaris.batch.{runId}` (counts only, no PII). They broadcast when `batch_tracking.live_updates.broadcast` is `true`, or — by default (`null`) — automatically when your app has a real broadcaster (`config('broadcasting.default') !== 'null'`); otherwise nothing is emitted. The v1 button uses polling regardless; apps with Echo can subscribe to the channel from their own component for a snappier, poll-free UI.

> **Limitation:** the active run is scoped by `action_name + user_id`, so a per-record **row** action disables across rows for that user while any of its runs is active. Fine for header/page actions (the common queued case).

### Config

The `batch_tracking` config is grouped: `database.tables.{runs,problems,results,staged_records}`, `database.pruning.{after_days,staged_after_days,chunk}`, `completion.{handlers,notify,failure_report}`, `review.notify`, `queue.{name,connection,throttle_window}`, `results.summary_limit`, `retries.max_wait` and `live_updates.{poll_interval,broadcast}` (plus top-level `enabled`). See [Configuration](configuration.md).

### Failure report (download)

When a **tracked or queued** run finishes with failures, its completion notification (in the Filament bell) carries **"Download failures (CSV)"** and **"Download failures (XLSX)"** actions. The file is generated **on click** from `solaris_batch_problems` (via openspout) and streamed through a **signed** download route — nothing is stored on disk, so it stays current until the run is pruned.

Toggle the actions globally with `batch_tracking.completion.failure_report` (default `true`), or per action with `->withFailureReport()` / `->withFailureReport(false)` (a `bool` or `Closure`) — per-action wins over config. The download URL is signed (tamper-proof); the route applies no per-user authorization by default — add your own middleware/gate to the `filament-solaris.batch-failures.download` route if downloads must be restricted beyond holding the signed link. Columns: `identifier`, `type` (failure/discard), `reason`, `input` (the row snapshot).

### Pruning old runs

`solaris:prune-batches` deletes old runs (their problems, results and staged rows cascade, and their [review files](configuration.md#review-files) are deleted) to keep the tracking tables tidy:

```bash
php artisan solaris:prune-batches --days=30 --force
```

Retention is **opt-in** — pass `--days=N` or set `batch_tracking.database.pruning.after_days` (default `null`); with no window at all (this one or the staged one below), the command refuses and deletes nothing. It removes only **terminal** runs (`Completed`/`Failed`/`Discarded`) finished before the cutoff, in chunks (`batch_tracking.database.pruning.chunk`, default 500); in-flight runs are never touched by this window.

Abandoned review runs (`Staged`, see [Review before writing](#review-before-writing)) have their own opt-in window, measured from their last activity (a comment, an exclusion, a refine turn): `--staged-days=N` or `batch_tracking.database.pruning.staged_after_days` (default `null`: never pruned). This window also takes `Processing` and `Staging` runs with [review files](configuration.md#review-files) that were idle as long: their process or worker was killed. The two windows are independent; the command needs at least one of them.

```bash
php artisan solaris:prune-batches --days=30 --staged-days=7 --force
```

`--force` skips the production confirmation (required for unattended runs). Schedule it yourself:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('solaris:prune-batches', ['--force'])->daily();
```

## User Input

Open a Filament modal before the action runs to collect runtime values (steering text, file paths, structured selections). Modal data is:

1. Auto-injected into the prompt as a `## User context` JSON block (top-level and per-batch in the records loop, alongside the `## Records` and `## Instructions` blocks).
2. Available as a `$userInput` named-arg in `->prompt()`, `->handleUsing()`, `->sourceRecords()`, `->count()`, and `->batchSize()` closures (Filament-style DI — declare the arg to receive it; omit it if you don't need it).

**Uploads that aren't stored** (`FileUpload` with `->storeFiles(false)`, a Livewire upload) are left out of the `## User context` block and the prompt's user input. Send them to the AI with [`->attachmentFromUserInput()`](#attachments). Closures in the same request get the upload objects. What is stored with a run (its config, `meta.userInput`, the `BatchSummary`), and so what a worker, a refine turn and an approve get, has an empty array in place of each upload. A `->multiple()` field keeps its count; a single upload is just `[]`. Don't read the file there.

### Free-text steering for single-call generation

```php
AiGenerateAction::make('generate-meta')
    ->userInput(UserInput::make()->fields([Textarea::make('focus')]))
    ->prompt(fn (array $userInput) => "Generate SEO meta. Focus: {$userInput['focus']}")
    ->outputSchema(fn ($schema) => [
        'title' => $schema->string(),
        'description' => $schema->string(),
    ])
    ->handleUsing(fn (array $data, array $userInput) => Cache::put('meta', $data));
```

### Spreadsheet-driven enrichment

```php
AiGenerateAction::make('enrich-from-spreadsheet')
    ->userInput(UserInput::make()->fields([
        FileUpload::make('csv')->acceptedFileTypes(['text/csv'])->required(),
        Textarea::make('focus')->placeholder('Tone, style, audience…'),
    ]))
    ->forModel(Article::class)
    ->prompt('Enrich each article for the requested audience.')
    ->sourceRecords(fn (array $userInput) => Article::query()
        ->whereIn('id', collect(parseCsv($userInput['csv']))->pluck('id'))
        ->get())
    ->updateRecords();
```

### Notes

- For sending uploaded files to the AI as Image/Audio/Document attachments instead of just exposing their paths in `$userInput`, see [Attachments](#attachments) below.
- `->withDefaultUserInput()` shows the default questions of the action's [preset](#presets).

## Attachments

`AiGenerateAction` sends user-uploaded files (or any `Files\File` instance) to the AI as native attachments — Image, Audio, or Document, auto-detected by MIME. Same three-channel API as `AiFormAction`:

```php
AiGenerateAction::make('enrich-from-spreadsheet')
    ->userInput(UserInput::make()->fields([
        FileUpload::make('csv')->acceptedFileTypes(['text/csv'])->required(),
    ]))
    ->attachmentFromUserInput('csv')   // ← send the file directly to the AI
    ->forModel(Article::class)
    ->prompt('Enrich each article using the rows in the attached spreadsheet.')
    ->sourceRecords(fn (array $userInput) => Article::all())
    ->updateRecords();
```

- `->attachmentField('upload')` — bind a parent-form `FileUpload` field. Add `->preventFilePathTampering()` to the field, or a changed request can send any file on the disk ([Security](security.md#paths-in-upload-fields)).
- `->attachmentFromUserInput('csv')` — bind a key from the UserInput modal. An upload field there accepts uploads only; a preset path needs `preventFilePathTampering(allowFilePathUsing: …)`.
- `->attachments(fn () => Image::fromUrl(...))` — supply files programmatically.

Resolution is **job-level**: the same `Files\File[]` flows to every per-batch AI call in the records loop. Disk resolution uses `config('filesystems.default')`.

## Generation Options

Tune the underlying text generation. All four options are optional — when not set, the resolver falls back to the config `default_*` keys, and ultimately to `laravel/ai`'s own attribute defaults.

```php
AiGenerateAction::make('seed-articles')
    ->forModel(Article::class)
    ->count(20)
    ->temperature(0.9)   // creativity for diverse seed data
    ->maxTokens(2000)
    ->maxSteps(5)
    ->topP(0.95)
    ->createRecords();
```

Setters accept `Closure` for runtime values:

```php
AiGenerateAction::make('seed-articles')
    ->temperature(fn () => auth()->user()->ai_creativity ?? 0.7)
```

`->strictSchema()` makes the provider follow the response schema to the letter, and `->providerOptions()` passes on settings of its own API: see [Strict schemas](configuration.md#strict-schemas--strictschema) and [Provider options](configuration.md#provider-options--provideroptions).

Resolution chain per option (highest wins): action → config `default_*` → `laravel/ai` default. See [Configuration](configuration.md) for the package-wide `default_temperature` / `default_max_tokens` / `default_max_steps` / `default_top_p` keys.

> [!NOTE]
> **Conversational refinement** in the `AiFormAction` sense is not supported on `AiGenerateAction`: `->conversational()` (with `true` or a Closure) throws an `InvalidArgumentException` when you configure the action; `false` is a no-op. To check the generated rows and let the AI revise them before anything is written, use `->withPreview()`: see [Review before writing](#review-before-writing).

## Testing

Use `AiGenerateAction::fake()` to swap the real AI call with a controlled fake in tests. Pass the raw array the AI should return (the same `{records, failed}` shape in `forModel` mode — see [Batching](#batching)).

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

AiGenerateAction::fake([
    'records' => [
        ['name' => 'Technology', 'slug' => 'technology', 'description' => 'Tech news.'],
        ['name' => 'Science', 'slug' => 'science', 'description' => 'Science articles.'],
    ],
]);
```

### Assertions

```php
// Was the action called at all?
AiGenerateAction::assertCalled();

// Was it called exactly N times?
AiGenerateAction::assertCalledTimes(1);

// Was it never called?
AiGenerateAction::assertNotCalled();

// Its laravel/ai prompt (use Laravel\Ai\Prompts\AgentPrompt):
AiGenerateAction::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Summarise'));

// Per-row / per-chunk handler Closures (class handlers are not recorded, so they stay queueable):
AiGenerateAction::assertRowsHandled(function (array $rows) {   // array<int, RowResult>
    expect($rows)->toHaveCount(2)->and($rows[0]->output['name'])->toBe('Technology');
});

// Inspect the EXACT value your ->handleUsing() handler received — a RowResult[]
// in forModel mode, or the raw array in custom-schema mode. Fails if no handler
// ran (->createRecords()/->updateRecords() don't invoke a handler).
AiGenerateAction::assertHandledWith(function (array $rows) {   // forModel mode: RowResult[]
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->output['name'])->toBe('Technology');
});

// custom-schema mode — the handler (and this assertion) get the raw array:
// AiGenerateAction::assertHandledWith(fn (array $data) => expect($data['taxonomy'])->toHaveCount(2));
```

The handler assertions also work under `Event::fake()`.

Simulate a provider failure with `AiGenerateAction::fakeError('...')`: the handler does not run and the generic error notification (`notifications.error`) is shown. The message reaches `SolarisResponseFailed` and the failure reasons, not the notification.

The fake only replaces the provider call, so the real `SolarisResponseReceived` / `SolarisResponseFailed` events fire and usage-tracking listeners can be exercised in tests without a live provider. The fake answers this action's calls only, inline and on the `sync` queue; a headless `AiGenerator` run needs `AiGenerator::fake()`.

See [Testing](testing.md) for the full testing guide.

---

## AiGenerator service (headless)

`AiGenerateAction` is the Filament wrapper around a reusable, framework-free
service: `Statikbe\FilamentSolaris\Generation\AiGenerator`. Use it directly from
jobs, listeners, or commands when you need a structured AI call without an action
button:

```php
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Support\GenerationOptions;

$result = AiGenerator::make()
    ->prompt('Summarise this support thread: '.$thread)
    ->schema(fn (JsonSchemaTypeFactory $s) => [
        'summary'   => $s->string(),
        'sentiment' => $s->string()->enum(['positive', 'neutral', 'negative']),
    ])
    ->provider('openai', 'gpt-4o-mini')
    ->options(new GenerationOptions(temperature: 0.2))
    ->runInline();

$result->data;            // ['summary' => '…', 'sentiment' => 'neutral']
$result->usage;           // Laravel\Ai\Responses\Data\Usage|null
```

`runInline()` returns a `GenerationResult` (or throws `Laravel\Ai\Exceptions\AiException`
on failure — there is no UI notification; presentation is the caller's job). It
fires the same `SolarisResponseReceived` / `SolarisResponseFailed` events as the
actions. Batch runs (inline or queued), headless review and the full setter list
are on the [AiGenerator](ai-generator.md) page.

### Chaining

Because `runInline()` returns the parsed data, you chain by feeding one result
into the next call — varying model, prompt, or schema per step:

```php
$draft = AiGenerator::make()
    ->prompt('Draft a blurb for: '.$name)
    ->schema(fn ($s) => ['blurb' => $s->string()])
    ->runInline();

$polished = AiGenerator::make()
    ->prompt('Tighten to two sentences: '.$draft->data['blurb'])
    ->provider('anthropic', 'claude-sonnet-4-5')
    ->schema(fn ($s) => ['blurb' => $s->string()])
    ->runInline();
```

### Testing headless runs

Fake the call with `AiGenerator::fake()` (or `fakeEach()` / `fakeError()`):

```php
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Generation\AiGenerator;

AiGenerator::fake(['summary' => 'All good', 'sentiment' => 'positive']);
// ... run code that calls AiGenerator ...
AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('support thread'));
```

See [Testing › AiGenerator](testing.md#aigenerator-headless-runs).
