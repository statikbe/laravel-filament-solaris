# AiGenerator

[← Back to README](../README.md)

`AiGenerator` is the headless engine behind `AiGenerateAction`. Use it wherever there is no
Filament action — a job, a listener, a command, a controller.

```php
use Statikbe\FilamentSolaris\Generation\AiGenerator;

$result = AiGenerator::make()
    ->prompt('Suggest a title for this article: '.$article->body)
    ->schema(fn ($s) => ['title' => $s->string()])
    ->runInline();

$result->data['title'];
```

A failed call throws `Laravel\Ai\Exceptions\AiException`. There is no notification: what the
user sees is up to the caller.

When [prompt logging](configuration.md#prompt-logging) is enabled (`prompt_logging.enabled`), single calls log
the prompt, the agent's schema and the response, like the Filament actions do.

## Single calls

Without `inputRows()` / `resultsTo()`, `runInline()` makes one structured call and returns a
`GenerationResult`:

| Property | |
|---|---|
| `data` | the parsed JSON object, sanitized when sanitizers are set |
| `usage` | `Laravel\Ai\Responses\Data\Usage`, or `null` |
| `conversationId` | the laravel/ai conversation id when the call stored one (a [`conversational()`](#conversational-calls) call with a user), else `null` |
| `response` | the raw laravel/ai `StructuredAgentResponse` |

The setters shared by single calls and batch runs:

| Method | |
|---|---|
| `prompt(string\|View\|Closure)` | a single call takes a string or a View; a closure is for [batch runs](#batch-runs-rows-in-records-out): called with each call's rows and the user input (`fn (array $rows, array $userInput) => …`), or with the user input alone on a run without source rows (`Rows::generate()` / `Rows::extract()`) |
| `schema(Closure)` | `fn (JsonSchemaTypeFactory $s) => [...]`, or derive it with [`forModel()`](#schemas-from-a-model-and-sanitizers) |
| `provider(string\|array\|Lab\|null, ?string $model)` | a provider, or a failover list; falls back to `ai.default_provider` / `ai.default_model` |
| `timeout(?int)` | seconds; falls back to `ai.default_timeout` |
| `options(GenerationOptions)` | `temperature`, `maxTokens`, `maxSteps`, `topP` (`Statikbe\FilamentSolaris\Support\GenerationOptions`) |
| `strictSchema(bool)` | the provider has to follow the schema; falls back to `ai.default_strict_schema` ([details](configuration.md#strict-schemas--strictschema)) |
| `providerOptions(array)` | settings of the provider's own API, by driver name ([details](configuration.md#provider-options--provideroptions)) |
| `attachments(array)` | laravel/ai `File`s or `UploadedFile`s (a Livewire upload included) sent with every call; an upload's type is detected from its contents, then the browser's type, then the extension |
| `tools(?iterable)` | laravel/ai tools |
| `forUser(?Authenticatable)` | the acting user: conversation participant, run owner, review access |
| `eventSource(string $name, ?string $class)` | the name (and class) on the `SolarisResponse*` / `SolarisBatch*` events and the run's `action_name` |

```php
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Exceptions\AiException;
use Statikbe\FilamentSolaris\Support\GenerationOptions;

class SummariseThread
{
    public function handle(Thread $thread): array
    {
        try {
            $result = AiGenerator::make()
                ->prompt(view('prompts.thread-summary', ['thread' => $thread]))
                ->schema(fn (JsonSchemaTypeFactory $s) => [
                    'summary' => $s->string()->required(),
                    'sentiment' => $s->string()->enum(['positive', 'neutral', 'negative'])->required(),
                ])
                ->provider('openai', 'gpt-4o-mini')
                ->options(new GenerationOptions(temperature: 0.2))
                ->eventSource('thread-summary')
                ->runInline();
        } catch (AiException $e) {
            report($e);

            return [];
        }

        return $result->data;
    }
}
```

Every call dispatches `SolarisResponseReceived` / `SolarisResponseFailed`, as from an action (see
[Usage tracking](usage-tracking.md)). To chain calls, feed one result's `data` into the next
generator's prompt.

## Presets

`->preset()` uses a [preset](presets.md) for the instruction, instead of `->prompt()`, for single calls and batch runs:

```php
AiGenerator::make()
    ->preset(ClassificationPreset::make()->context('a tech blog'))
    ->forModel(Article::class)->only(['category'])
    ->inputRows(Rows::from($articles))
    ->resultsTo(Update::records())
    ->runQueued();
```

Its provider, model, timeout and options count where the generator has none of its own. The same rules apply as
[on the action](ai-generate-action.md#presets). A single call has no records: pass the content in an attachment, or use
`->prompt()`.

## Conversational calls

`conversational()` makes the call conversational: the model also returns a `_message` (a short
note to the user) beside the structured data, and the conversation is attached to the user
when one is known (`forUser()`).

```php
$result = AiGenerator::make()
    ->prompt('Draft a reply to this ticket: '.$ticket->body)
    ->schema(fn ($s) => ['reply' => $s->string()])
    ->conversational()
    ->forUser($user)
    ->runInline();
```

Send the next message with `continueConversation()`, on a generator built like the first:

```php
$next = AiGenerator::make()
    ->prompt('Draft a reply to this ticket: '.$ticket->body)
    ->schema(fn ($s) => ['reply' => $s->string()])
    ->forUser($user)
    ->continueConversation($result->conversationId, 'Make it shorter');

$next->data['reply'];   // the whole answer again
```

- It is stored in the same conversation, for the user of this call. Run laravel/ai's conversation migrations first
  (see [the requirements](ai-form-action.md#conversational-refinement)). Without a user the first call
  stores nothing, so there is no id to continue with.
- A third argument takes files for this message. The conversation has the earlier ones (of its last
  50 messages): the generator's `attachments()` are not sent again.
- **Check whose conversation it is** before you use an id that came from a request: Solaris doesn't.
- An AI error throws an `AiException`, as in `runInline()`.

Conversational mode only applies to a single call. Combining it with a batch run (`inputRows()` / `resultsTo()`) throws an `InvalidArgumentException`.

## Schemas from a model and sanitizers

A single call can derive its schema from an Eloquent model with `forModel()`, narrowed by
`only()`, `except()`, `columnHints()` and `columnEnums()` — the same schema a batch run uses.

```php
$result = AiGenerator::make()
    ->prompt('Draft a category for: '.$brief)
    ->forModel(Category::class)
    ->except(['slug'])
    ->columnHints(['description' => 'One short sentence.'])
    ->sanitize(new StripTagsSanitizer)
    ->runInline();
```

`forModel()` and `->schema()` both define the response schema; setting both on a single call
throws an `InvalidArgumentException`. Use one.

`sanitize()` and `sanitizeField()` clean the generated string values. `$result->data` holds the
sanitized values; `$result->response` is the raw laravel/ai response, untouched. Only top-level
string values are sanitized: strings nested inside arrays are left as they are. On a
`conversational()` call the model's `_message` is a top-level string too, so it is sanitized as
well — it is shown to the user in the preview conversation.

## Batch runs: rows in, records out

A batch run is described by three objects: what goes in (`Rows`), where the results go
(`Create` / `Update`), and how it runs (`Inline` / `Queued`). Run options only exist on a
run, so a single call has nothing batch-shaped to misconfigure.
[AiGenerateAction](ai-generate-action.md) keeps a flat API (`->sourceRecords()`, `->count()`,
`->createRecords()`, …) and builds these objects for you. The replacements for `AiGenerator`'s
old flat setters are listed in the [CHANGELOG](../CHANGELOG.md).

```php
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
```

### Generate new records

`Rows::generate($count)` asks for `$count` new records in a single AI call; `Create::records()`
writes them. Both need `forModel()`.

```php
$summary = AiGenerator::make()
    ->prompt('Invent product categories for a garden shop.')
    ->forModel(Category::class)
    ->inputRows(Rows::generate(20)->userInput(['season' => 'spring']))
    ->resultsTo(Create::records())
    ->runInline();
```

`Create::records()` without `inputRows()` generates one record. `Rows::generate()` takes only
`userInput()`: per-call size and context columns mean nothing for a single from-scratch call.

### Extract records

`Rows::extract()` reads every record in the input: a photo, a PDF, or text in the prompt. Use it
when only the input knows how many records there are. `Rows::generate()` puts "Generate N records."
in the prompt, and a model that follows it stops at N.

```php
$run = AiGenerator::make()
    ->prompt('Read every product (name, sku, price) from the attached price list.')
    ->attachments([$upload])                       // an UploadedFile or a laravel/ai File
    ->forModel(Product::class)
    ->only(['name', 'sku', 'price'])
    ->inputRows(Rows::extract())
    ->resultsTo(Create::records())
    ->stageQueued();                               // or runInline() / runQueued() / stageInline()
```

It is a single AI call, like `Rows::generate()`, and takes only `userInput()`.

**Nothing found.** On a run without source rows (`extract()` or `generate()`), an answer with an
empty `records` list completes the run with 0 rows: `BatchSummary::$nothingFound` is true and the
completion notification says "No records were found." A staged run then ends `Completed` instead of
`Staged`, because there is nothing to review; `SolarisBatchCompleted` is dispatched and no completion
handlers run. The same goes for a staged run whose `Rows::from()` source is empty. Check `$run->status` after `stageInline()` before you open a review. When the AI only
reports `failed` entries ("photo too blurry"), the review opens as usual, so the reasons are seen.

**No usable answer.** An answer without `records` and without failures, or one that was cut off at
the token limit, fails with `AI response error: …` and is not retried. For a long list, raise
`maxTokens` or split the input.

### Enrich existing records

`Rows::from()` takes an array, a collection, an Eloquent collection or an Eloquent
`Builder` (a `Builder` is run with `->get()` first, so it is loaded fully into memory at `Rows::from()`; for very large sets, chunk at the call site). `Update::records()` writes the generated
values back onto each source model.

```php
$summary = AiGenerator::make()
    ->prompt('Write a short description for each product.')
    ->forModel(Product::class)
    ->only(['description'])
    ->inputRows(
        Rows::from(Product::query()->whereNull('description'))
            ->perCall(25)                        // rows per AI call (default 10)
            ->context(['name', 'category'])      // columns shown to the model per row
            ->userInput(['tone' => 'friendly'])  // free-form input for the prompt
    )
    ->resultsTo(Update::records())
    ->runInline();
```

The setters on `Rows` can be called before or after `inputRows()`: values are read when the
run starts.

#### Rows without any context column

With `->context([...])`, a row that has **none** of the context columns (an array without any of
those keys, a model without any of those attributes once the primary key and timestamps are
dropped) would reach the model with nothing but its identifier. It is not sent: it fails before
the AI call with `none of the prompt context columns (name, category) are in this row` (not an
error, so a reviewer sees the reason as is). A row with at least one of them is sent as before,
the other rows of its AI call too; a call whose rows all fail this way is not made. This holds
for batched, [one-call-per-row](#one-call-per-row-onepercall), queued and
[staged](#review-before-writing) runs. Without `->context()` every row is sent; `Rows::generate()`
has no input rows to check.

### Your own data: `runData()`

`runData()` hands data to your own code, such as the id of the record an import belongs to. The AI
never sees it: it is not in a prompt, the prompt log, a usage event or the review, and prompt
closures don't get it.

```php
AiGenerator::make()
    ->prompt('Read every printed word on the page.')
    ->attachments([$photo])
    ->forModel(DictationWord::class)
    ->only(['text', 'answer'])
    ->runData(['word_list_id' => $list->id])
    ->inputRows(Rows::extract())
    ->resultsTo(Handle::bulk(AddWords::class))   // reads $rows[0]->runData['word_list_id']
    ->runQueued();
```

Read it from [`RowResult::$runData`](#send-results-to-your-code-handleusing--handlebulk),
[`WrittenRecord::$runData`](#act-on-what-was-written-afterwritten--afterchunkwritten) and
`BatchSummary::$runData` (completion handlers and the completion message).

It takes plain values only: strings, numbers, booleans, null and arrays of these. Anything else
throws at the setter; for a model, pass its key. It needs `resultsTo()`. It is stored readable with
the run: ids, no secrets (see [Security](security.md#run-data)).

### Fixed attributes: `Create::records()->fixedAttributes()`

Values you set on every created record, such as a foreign key:

```php
->resultsTo(Create::records()->fixedAttributes(['project_id' => $project->id]))
```

- The AI is not asked for these columns: they are left out of the schema, also without `only()`, and
  also on a refine turn.
- Your value wins over anything the AI returns, and is not sanitized.
- It is saved even when the column is not `$fillable`. The AI's values still go through `fill()`.
- Every key must be a column of the model's table, checked before the AI call.
- Plain values, backed enums and dates. For a model, pass its key.

A value the database refuses fails the row with `write error: …`. Only `Create` has them.

### Run inline

`runInline()` returns a `BatchSummary` (`succeeded`, `failed`, `discarded`, `status`,
`hookErrors`, `results` / `resultsTruncated`, `message`, [`runData`](#your-own-data-rundata), `failureReason`, `total()`, and `runId` / `run()` when
tracked). Options go in an `Inline` object:

```php
$summary = $generator->runInline(
    Inline::make()
        ->track()                               // persist a SolarisBatchRun + problems
        ->onCompletion([NotifyTheTeam::class])  // BatchCompletionHandler classes
        ->failureReport(false)                  // no failure-report download links
);
```

Without `track()` nothing is persisted: you get the summary and the writes. Completion
handlers and the failure report work as described for
[AiGenerateAction](ai-generate-action.md).

### Run queued

`runQueued()` dispatches a batch of per-chunk jobs and returns the persisted `SolarisBatchRun`;
the outcome arrives through events and completion handlers. A queued run always tracks.

```php
$run = $generator->runQueued(
    Queued::make()
        ->onCompletion([NotifyTheTeam::class])
        ->failureReport()
);
```

Queued runs need a `Create` / `Update` destination or a `Handle` destination with a class handler, and a closure sanitizer cannot be
serialised to the worker: use a `Sanitizer` class instead.

**Tools and closures on the worker.** `tools()` cannot be serialised, so without help a queued run makes its AI calls without the generator's tools. Register a [configurator](#configurators-reviewusing) with `->reviewUsing()` and every job rebuilds the generator and calls its `configure()`, which restores the tools:

```php
$run = AiGenerator::make()
    ->prompt('Enrich each company.')
    ->forModel(Company::class)
    ->tools([new LookupVat])
    ->inputRows(Rows::from($companies)->perCall(20))
    ->resultsTo(Update::records())
    ->reviewUsing(CompanyEnrichment::class)   // configure() adds ->tools([new LookupVat])
    ->runQueued();
```

With a configurator, `runQueued()` also accepts a closure sanitizer, a closure `afterWritten` / `afterChunkWritten` hook, a closure handler and a closure `retryWhen`: the configurator must restore each one, and a job whose rebuilt generator misses one fails before its AI call (see [What the restore check checks](#what-the-restore-check-checks)). A closure `completionMessage()` is still rejected. The prompts, rows and files are still prepared in the request and travel in the jobs; only the generator's tools, sanitizers and destination come from the rebuild. Without a configurator nothing changes: tools are dropped and closures are rejected.

### Queue, connection and throttle

By default every job (the chunk jobs and the finalizer) lands on the app's default queue and connection. Choose them per run:

```php
Queued::on('imports')          // or Queued::make()->queue('imports')
    ->connection('redis')
    ->throttle(perMinute: 10, key: 'openai');
```

Resolution order, first match wins: the run option, then the action (`->queue()` / `->queueConnection()`), then the panel plugin (`->queue()` / `->queueConnection()`), then `batch_tracking.queue.name` / `.connection` in `config/filament-solaris.php`, then the app default. The choice applies to all chunk jobs and to `FinalizeRun`. Inline runs ignore it.

`throttle()` is a **shared rate limit**: all throttled runs using the same `key` (default `solaris`) share one limit, because provider limits are per API key, not per run. Each job checks its own `perMinute`, so use the same value for every run that shares a key. The limit is skipped when a job runs synchronously (the `sync`, `deferred` and `background` drivers, and `failover` falling back to sync). Give throttled runs a dedicated queue, so their waiting jobs do not hold up other work.

A throttled job gets a retry window instead of a single attempt: it may be released and picked up again until the window has passed. The window counts from dispatch: `batch_tracking.queue.throttle_window` minutes (default 1440), stretched per run to cover its size (`ceil(jobs / perMinute) + 60` minutes when that is longer). The run's jobs are also spread out at dispatch (job *i* waits `i / perMinute` minutes, at most 15 minutes because Amazon SQS rejects longer delays), so they do not all hit the limit at once; the rate limit paces the rest of a large run.

A real exception, including a timeout, still fails a throttled job at once (`maxExceptions = 1`). Only a hard crash (out of memory, SIGKILL) can make it run again within the window: safe as long as it had not written anything yet. Once it started writing, a reappearance fails with `Solaris job interrupted after writing started; not re-run to avoid duplicate writes.`; rows written just before such a crash exist but are counted as failed (rare). The same guard catches two instances of one job running at once (a `retry_after` shorter than the job's run time): the second fails as a whole instead of writing, and when the first already recorded its rows nothing is counted twice. While the first is still running, though, both may record — keep `retry_after` above the worker's `--timeout` (see Retries).

Job-level failures (window exceeded, the guard above, a crash on the last attempt, any exception thrown while the job runs) record the job's rows as failed with `job failed: <message>`, so counts add up and the failure report lists them. A failure thrown while the job runs is recorded before Laravel's batch bookkeeping, so the completion summary and notification include it. Failures the worker decides on (retry window exceeded, hard crash) are recorded by the job's `failed()` hook, which Laravel may run after the run was finalised: the run row's counts still end correct, but the completion summary and notification may not include those rows.

The re-run guard and the "already recorded" marker (which stops a job's rows being counted twice) live in the cache, so for every queued run, throttled or not, the cache store must be shared by all workers (not `array`, not a per-host `file` store). A finished job's rows are never counted twice, and a `SolarisBatchProgressed` listener that throws no longer fails a finished job. Jobs are not upgrade-safe: let the queue drain before you upgrade the package.

Run-level attachments are copied into every job; prefer disk-backed files for large queued runs. A provider's `Retry-After` is honoured by [AI-call retries](#retries) when you enable them.

### Act on what was written: `afterWritten()` / `afterChunkWritten()`

`Create` and `Update` take two hooks, one of each kind per destination. `afterWritten()` runs
once per successfully written row, `afterChunkWritten()` once per AI call with the rows of that
call that were written (never with an empty list; for a from-scratch create the whole response
is one chunk). A hook is a closure or a class-string implementing `AfterWritten` /
`AfterChunkWritten`; classes are resolved from the container (constructor injection works, a
fresh instance per call). Resolution happens per call, so a stateful hook must be bound as a
singleton in the container to accumulate across rows.

```php
$generator->resultsTo(
    Create::records()
        // once per written row, e.g. write a related row next to the new model
        ->afterWritten(function (WrittenRecord $record) {
            $record->model->decisions()->create(['source' => $record->input['name'] ?? null]);
        })
        // once per AI call, e.g. invalidate a cache
        ->afterChunkWritten(function (array $written) {
            Cache::forget('proposals');
        })
);
```

Or as classes (required for queued runs):

```php
class RecordFieldDecisions implements AfterWritten
{
    public function __construct(private DecisionWriter $writer) {}

    public function handle(WrittenRecord $record): void
    {
        $this->writer->for($record->model);
    }
}

Create::records()->afterWritten(RecordFieldDecisions::class);
```

A `WrittenRecord` carries:

- `identifier`: the primary key for `Update`; for `Create` with source rows, the row's position
  **within its AI call** (the chunk-local `_index`, which repeats across calls: with `perCall(10)`
  rows 0 and 10 both have identifier `0`); `$record[$identifierKey] ?? $index` for a from-scratch
  create. Do not use it as a stable reference: correlate via `input` (the source row) or `model`.
- `model`: the model after the write (created or updated).
- `input`: the source row as given (a `Model` or an array) inline; the plain-array descriptor on
  the queued worker; `null` for a from-scratch create.
- `metadata`: each written field's metadata with [`->fieldMetadata()`](#field-metadata) on
  (field => keys, e.g. `['email' => ['evidence' => 'derived']]`), `[]` otherwise.
- `runData`: the run's [own data](#your-own-data-rundata) (`[]` when none).

Order is per row `write` then `afterWritten`, then `afterChunkWritten` once for the chunk. There
is no transaction around a write and its hook. A row whose `afterWritten` threw is still passed
to `afterChunkWritten`, as it was written.

A hook that throws never fails the row: it stays written and counted as succeeded. The throw is
`report()`ed (it is a bug in your code), and recorded as a `hook_error` problem
(`row hook error: <message>` / `chunk hook error: <message>`; a chunk error once per row of the
chunk). It shows in the failure report and in the log manifest, and `BatchSummary::$hookErrors`
carries the count. The completion notification offers the report link when there are hook
errors, but stays green when nothing failed.

Setting a hook twice, or a class that does not implement the interface, throws an
`InvalidArgumentException` at the setter. `runQueued()` with a closure hook throws a
`RuntimeException` before dispatch: use a class (or restore the closure with a
[configurator](#configurators-reviewusing)).

### Send results to your code: `Handle::using()` / `Handle::bulk()`

Not every run wants write-back. `Handle` hands each generated row (or each AI call's rows) to your
own code, which decides what to store. `Handle::using()` runs once per row, `Handle::bulk()` once
per AI call with every matched row of that call. A handler is a closure (inline runs only) or a
class-string implementing `RowHandler` / `ChunkHandler`, resolved from the container (once per
run inline, once per job on the queue worker). Return values are ignored unless you turn on [`->collectResults()`](#collected-results--collectresults).

```php
AiGenerator::make()
    ->prompt('Flag implausible values.')
    ->schema(fn (JsonSchemaTypeFactory $s) => [
        'plausible' => $s->boolean()->required(),
        'reason' => $s->string()->required(),
    ])
    ->inputRows(Rows::from($fields)->perCall(20)->context(['label', 'value']))
    ->resultsTo(Handle::using(StoreFinding::class))
    ->runQueued();

class StoreFinding implements RowHandler
{
    public function handle(RowResult $row): mixed
    {
        Finding::updateOrCreate(['key' => $row->key], $row->output + ['field_id' => $row->source['id']]);

        return null;
    }
}

// Per AI call: receives array<int, RowResult>
->resultsTo(Handle::bulk(fn (array $rows) => Finding::insert(array_column($rows, 'output'))))
```

A `Handle` run needs a response schema: either `->schema()` (it works batched: the
`records[]` / `failed[]` envelope with the identifier wraps your per-record schema; on the queue
it is resolved once at dispatch) or `->forModel()` (the handler gets the attribute array, nothing
is written). Without `inputRows()`, one record is generated and handed to the handler. There are
no `afterWritten()` hooks on `Handle`: the handler is the follow-up.

A `RowResult` carries:

- `output`: the parsed record, sanitized, identifier removed.
- `source`: the source row as given inline (a `Model` or an array); the plain-array descriptor on
  the queue worker; `null` for `Rows::generate()`.
- `attachments`: files sent with this row: `[]`, or the row's own files in a [one-call-per-row](#one-call-per-row-onepercall) run.
- `index`: the row's position in the **whole run** (0-based, across AI calls), unlike
  `WrittenRecord::$identifier` which restarts per call. For `Rows::generate()` it is the
  generated record's position.
- `key`: `"{runId}:{index}"`, stable per row, for idempotency. An untracked inline run uses one
  UUID generated per run as the prefix.
- `runId`: the `SolarisBatchRun` id of a tracked or queued run, `null` for an untracked inline run.
- `userInput`: the run's user input (`[]` when none), so a class handler can read per-run options.
- `runData`: the run's [own data](#your-own-data-rundata) (`[]` when none). The AI never sees it.
- `metadata`: each field's metadata with [`->fieldMetadata()`](#field-metadata) on (field => keys),
  `[]` otherwise. `output` always holds the plain values.

A handler that throws fails the row, not the run: per row, that row becomes a failure with reason
`handler error: <message>`; per chunk, every row passed to the handler does. The run continues,
failures show in the failure report, and the exception is `report()`ed once per failed call (once
per chunk for `Handle::bulk()`, after the handler's tries are used up; `Create` / `Update` write
failures are not reported). Rows
the AI itself failed never reach the handler. On handler runs, failure identifiers (problem rows,
failure report) carry the run-wide `index`, so a failed row matches the `key` you may already have
processed.

`runQueued()` needs a class handler; a closure throws a `RuntimeException` before dispatch,
unless a [configurator](#configurators-reviewusing) restores it.

#### Rejecting a row

Not every failure is an error. When your code decides a row must not be stored ("A user with
email … already exists."), throw a `RowRejected` (or any exception implementing
`Statikbe\FilamentSolaris\Contracts\RejectsRow`):

```php
use Statikbe\FilamentSolaris\Exceptions\RowRejected;

class CreateUser implements RowHandler
{
    public function handle(RowResult $row): mixed
    {
        if (User::where('email', $row->output['email'])->exists()) {
            throw RowRejected::because("A user with email {$row->output['email']} already exists.");
        }

        return User::create($row->output);
    }
}
```

The row fails with the message **as written**: no `handler error:` prefix, not flagged as an
error (the review, the problems table and the failure report show it to everyone as is, where an
error reads "An error occurred while processing this row."), **never retried** whatever `tries()`
or `retryWhen()` say, and **not** `report()`ed. A `Handle::bulk()` handler that throws one rejects
its whole chunk with that reason. The same goes for `Create` / `Update` writes: a `RowRejected`
thrown while the record is saved (a model observer, a `creating` / `updating` listener) fails the
row with its reason instead of `write error: …`. Inline, queued and on [review approve](#review-before-writing) alike.

Not from [`afterWritten()` / `afterChunkWritten()`](#act-on-what-was-written-afterwritten--afterchunkwritten):
the row is written by then, so a throw there stays a hook error.

### One call per row: `onePerCall()`

Some workflows want one AI call per document or row, each with its own files: a folder of
invoice PDFs, one proposal per invoice. `Rows::from(...)->onePerCall()` makes the row itself the
unit of a call. It works with every destination: `Create`, `Update`, `Handle::using()` and
`Handle::bulk()`.

```php
AiGenerator::make()
    ->prompt('Propose a booking for this invoice.')
    ->schema(fn (JsonSchemaTypeFactory $s) => [/* proposal fields */])
    ->attachments([$vatRules])                       // run-level: sent with every call
    ->inputRows(Rows::from($documents)
        ->onePerCall()
        ->context(['supplier', 'received_at'])
        ->attachments(fn (StagedDocument $doc) => [$doc->pdf()]))   // this row's files
    ->resultsTo(Handle::using(CreateProposal::class))
    ->runQueued();
```

`onePerCall()` returns a `PerRowSource` (it has `context()`, `userInput()` and `attachments()`, but
no `perCall()`). Calling it after an explicit `->perCall($n)` throws an `InvalidArgumentException`.
`Rows::generate()` and `Rows::extract()` have no `onePerCall()`.

**Per-row files.** `->attachments(fn ($row) => File|File[])` receives the source row as given (a
`Model` or an array) and returns a `File` (or an `UploadedFile`) or an array of them. Inline, the closure runs just
before each row's call; queued, it runs when the job is dispatched, so the files must be
disk-backed or base64 (the same rule as run-level files on the queue). Run-level `->attachments()`
on the generator still go to every call, first. `RowResult::$attachments` holds the row's own files
only, not the run-level ones.

**What differs from batched mode:**

- *Prompt*: your instruction, the user input, and a single `## Record` block with the row's
  context columns. No `_index`, no echo-the-identifier or `failed[]` instructions. A closure prompt
  still receives `$rows`, an array with the one row.
- *Schema*: used as-is, with no `records[]` / `failed[]` envelope.
- *Identifiers*: `index` and failure identifiers are the row's position in the run.
- *Hooks*: a "chunk" is one row, so `afterChunkWritten()` and `Handle::bulk()` receive one row per
  call.

**Failures.** A row fails, and only that row, with reason:

- `attachments error: <message>`: its files could not be resolved; no AI call is made.
- `AI call error: <message>`: the call threw, or returned no JSON object (a non-empty JSON list
  counts as none).
- `write error: …` / `handler error: …`: the destination failed, as in batched mode.

A prompt closure or View that throws is not a row failure: it is a bug in your code, so it
propagates out of `runInline()` / `runQueued()`, as in batched mode.

An empty object (`{}`) is a valid result, not a failure. The model cannot mark a row as failed in
this mode (there is no `failed[]` list): a handler that wants to reject a result throws.

**Queued.** `runQueued()` dispatches one job per row. A row whose files cannot be resolved or
serialised (a throwing closure, a non-serialisable file, a `local-*` path) fails at dispatch with
`attachments error:`; the other rows are still dispatched. If every row fails that way, no job
runs and the run is finalised immediately with status Completed and 0 succeeded (row failures never
mark a run Failed: that status means cancelled or a job-level failure). A problem with the run-level
attachments still aborts `runQueued()`, as does a prompt closure or View that throws: every row's
prompt is rendered before the run row is created, so neither leaves a run behind. The jobs and their
serialised row files are collected and sent in one `Bus::batch`, so base64 row files are held in
memory until dispatch; prefer disk-backed files for large documents. Run-level `->attachments()`
are copied into every per-row job's payload: on large runs keep them disk-backed rather than
base64, or each job may exceed the queue's message size limit (SQS allows 256 KB).

### Retries

Transient failures (rate limits, an overloaded provider, a dropped connection) should not lose rows. Two independent settings retry the failed step **in place**: the AI call again, or the handler again for that row. There is no job-level re-run, so nothing is counted twice. Both are off by default.

```php
AiGenerator::make()
    // ...
    ->resultsTo(Handle::using(CreateProposal::class)
        ->tries(3)                              // handler: 1 attempt + 2 retries
        ->backoff([10, 60])                     // seconds before retry 1, 2
        ->retryWhen(SkipValidationErrors::class))
    ->runQueued(Queued::on('ai')->retries(3, backoff: [5, 30, 120])); // AI calls
```

| Where | Method | Notes |
|---|---|---|
| `Inline`, `Queued` | `->retries(int $times, int\|array $backoff = [5, 30, 120])` | `$times` is the number of **retries** after the first attempt; `retries(0)` is off (the default). Applies to every destination (`Create`, `Update`, `Handle`): when an AI call fails nothing has been written yet, so repeating it is safe |
| `Handle` | `->tries(int $tries)` | total attempts per row (per chunk for `Handle::bulk()`), at least 1, default 1 |
| | `->backoff(int\|array $seconds)` | default `[5, 30, 120]` |
| | `->retryWhen(class-string<RetryDecider>\|Closure $decide)` | decides for exceptions that are not `NotRetryable` (default: retry); `NotRetryable` still vetoes |

`$backoff` is an int (the same wait before every retry) or a list per retry (the last value repeats). A negative value, an empty list, `retries(<0)` or `tries(<1)` throws an `InvalidArgumentException`. Retries cover batch runs only; single calls and `AiFormAction` are not retried. `Create` / `Update` keep a single write attempt.

**Which AI errors are retried.** The same rule as laravel/ai: a `FailoverableException` (rate limited, provider overloaded, connection error) is retried. `InsufficientCreditsException` is not (laravel/ai fails over to the next provider on it, but its own retry skips it), and an `InsufficientCreditsException` anywhere in the exception chain vetoes a retry. Anything else, such as an invalid API key or a schema error, fails at once.

**How it composes with laravel/ai.** laravel/ai already retries a rate-limited response once itself when its `Retry-After` is 10 seconds or less, and fails over across the providers you configured with `->provider([...])`. Solaris retries wrap the **whole** call, so they run after every configured provider has failed: provider failover first, then the retry with backoff.

**The wait** before a retry is `max(backoff, the provider's Retry-After)`, capped at `batch_tracking.retries.max_wait` (seconds, default 60). `Retry-After` is read from the HTTP response of the failed call, as seconds (a decimal rounds up) or an RFC 7231 HTTP date (a past date counts as 0); when absent, negative or unparsable it is ignored. The wait is a `Sleep` inside the step, so:

- On the queue, a sleeping worker is busy, and the timeouts must be ordered `retry_after` (the queue connection's, in `config/queue.php`) > the worker's `--timeout` > the job's worst case. A job whose worker times out fails as a whole (`job failed: …`). The worst case per job:
  - AI calls: about `retries × max_wait + (retries + 1) × provider timeout × number of providers` (one call per job: the chunk's, or the row's with `onePerCall()`). laravel/ai's own retry of a short `Retry-After` (≤ 10 s) can add a little on top.
  - Plus, with `Handle::using()` on a batched chunk: `rows × (tries − 1) × max_wait` (each row's handler retries run one after the other); `Handle::bulk()` adds `(tries − 1) × max_wait`.

  With the defaults `retries(3)` and `[5, 30, 120]` capped at 60 seconds, a job sleeps up to 5 + 30 + 60 = 95 seconds before any call time, so Laravel's default `--timeout=60` is too short.
- Inline, the retries extend the request or command. Keep inline retries small.
- A throttled job counts once against the rate limit, not once per retry.
- A batched retry rebuilds the prompt, so a prompt closure runs again for each attempt.

**Failures stay as before.** After the last attempt the rows fail with the last error's message (`AI call error: ...` per row, the chunk's rows when batched); the attempt count is not added to the reason. The "writing started" marker is only set after a successful response, so a retried call never sets it early.

**Handler retries.** The handler is called again with the **same** `RowResult`, so `$result->key` is stable across attempts: use it as the idempotency key for your own side effects (an API call, an insert); a retry cannot undo what an earlier attempt already did. For `Handle::bulk()` the whole chunk call is repeated with the same `RowResult`s. An exception implementing `Statikbe\FilamentSolaris\Contracts\NotRetryable` is never retried (the row fails at once), nor is a [row rejection](#rejecting-a-row); for any other exception `retryWhen` decides, and without one the row is retried. The wait is `backoff`, capped at `max_wait` (no `Retry-After`: it is your code). After the last attempt the row fails with `handler error: <message>` and the last exception is `report()`ed once; a retry that succeeds reports nothing.

```php
use Statikbe\FilamentSolaris\Contracts\NotRetryable;
use Statikbe\FilamentSolaris\Contracts\RetryDecider;

class ProposalRejected extends RuntimeException implements NotRetryable {}

class SkipValidationErrors implements RetryDecider
{
    public function shouldRetry(Throwable $e): bool
    {
        return ! $e instanceof ValidationException;
    }
}
```

`retryWhen()` takes a class implementing `RetryDecider` (resolved from the container, so it works on the queue) or a `Closure(Throwable): bool` (inline only: `runQueued()` rejects it, like other closures).

**Usage events.** `SolarisResponseFailed` is dispatched for every failed attempt and `SolarisResponseReceived` once for the successful one. A listener (or the usage logger) that throws is reported and ignored: it never fails the call or replaces the AI error the retry decides on. See [Usage tracking](usage-tracking.md). To test retries, see [Testing](testing.md#simulating-retries).

### Collected results: `->collectResults()`

A run's summary carries counts only. `->collectResults()` on `Create`, `Update` or `Handle` also records *what* each accepted row produced, so a notification can link to it. It is off by default and costs nothing until you turn it on. The results live in the `solaris_batch_results` table, created by `create_solaris_batch_results_table`, one of the package migrations.

```php
->resultsTo(Handle::using(CreateProposal::class)->collectResults())
// or Create::records()->collectResults() / Update::records()->collectResults()

$summary = $generator->runInline(Inline::make()->track());
$summary->results;           // array<int, SolarisBatchResult|CollectedResult>, the first N by index
$summary->resultsTruncated;  // true when more exist than the cap

SolarisBatchRun::find($id)->results()->with('subject')->get();   // everything, for a tracked or queued run
```

What is stored, one result per accepted row (a row that failed, or whose handler threw, stores none):

- **`Create` / `Update`**: the written model as the `subject` (`$result->subject`, a morph relation), no value.
- **`Handle::using()`**: a returned Eloquent `Model` becomes the `subject`; anything else becomes `value` (JSON).
- **`Handle::bulk()`**: the return value is spread over the chunk's rows (see below).
- `index`: the row's position in the whole run. For a write run it is the run-wide row position; for a from-scratch `Create` it is the position in the AI's response.
- `key`: `"{runId}:{index}"`, the same key as `RowResult::$key` (a per-run UUID prefix when the run is untracked).

Results live in `solaris_batch_results` (`batch_tracking.database.tables.results`) and are deleted with their run by `solaris:prune-batches`. `subject_type` uses `getMorphClass()`, so it respects your morph map; with an enforced morph map the subject model must be mapped, otherwise that row's result fails to store (reported, the run continues). `subject_id` is a string, so integer, UUID and ULID keys all work.

**Stored values.** Values are JSON-encoded:

- An Eloquent model nested anywhere inside a value is reduced to a reference `['type' => <morph class>, 'id' => <key>]`, never a dump of its attributes.
- `DateTime`s are stored as ATOM strings. An empty object is stored as `[]`.
- A value deeper than 64 levels or with more than 10 000 nodes, a cyclic value, or anything else that can't be JSON-encoded is stored as `value = null`. The error is `report()`-ed and the row stays succeeded.
- Collection never changes `succeeded` / `failed`. A failure to store a result is `report()`-ed and does not fail the row.

**Spreading a `Handle::bulk()` return.** A chunk handler sees many rows but returns one value, so the value is matched to rows in this order:

1. A list with exactly as many items as the chunk has rows: matched **by position**, in the order the rows were passed.
2. Otherwise, if every key is one of the chunk rows' `index` values, or every key is one of the rows' `key` values: matched **by key**; a row without an entry gets an empty result.
3. Otherwise the whole value goes on the **first row** and the others get empty results. Unknown or extra keys land here too.

Each spread item is treated like a per-row return (a `Model` becomes the `subject`, anything else the `value`). A returned `Collection` (any `Enumerable`) is spread like its array, so `collect($rows)->map(...)` works as is. Other `Arrayable` objects are not converted and go whole on the first row.

**The summary.** `$summary->results` holds the first `batch_tracking.results.summary_limit` results (default 100) ordered by `index`, and `resultsTruncated` is set when there are more. Tracked and queued runs give `SolarisBatchResult` models with `subject` eager-loaded. An untracked inline run has no run row, so it keeps the results in memory and returns `CollectedResult` value objects (`index`, `key`, `value`, `subject`). Queued runs fill them in `FinalizeRun`. If reading the results table fails (for example collection is on but the migration was not run), the error is reported and the run still completes: a queued run gets empty results, a tracked inline run falls back to the in-memory results.

> **Surrounding transactions:** with the `sync` queue driver a batch runs inside `Batch::add()`'s database transaction. On Postgres a failed statement aborts the whole transaction, even when the error is caught. The results insert and the summary read therefore each run in their own nested transaction (a `SAVEPOINT` when one is already open), so a failure there is rolled back to the savepoint and reported, and the surrounding transaction carries on.

### Completion message: `->completionMessage()`

By default the completion notification says "N succeeded". When your app knows more (three of those need attention), write the title yourself with `->completionMessage()` on `Inline` or `Queued`:

```php
$generator->runInline(Inline::make()->track()->completionMessage(
    // The handler returns an array like ['needs_relation' => true], stored as the result's value.
    fn (BatchSummary $summary, array $results) => "{$summary->succeeded} proposals, ".
        collect($results)->filter(fn ($r) => $r->value['needs_relation'] ?? false)->count().' need a relation',
));

$generator->runQueued(Queued::make()->completionMessage(ProposalsReadyMessage::class));

class ProposalsReadyMessage implements CompletionMessage
{
    public function message(BatchSummary $summary, array $results): ?string
    {
        return "{$summary->succeeded} proposals are ready";
    }
}
```

- A class implementing `Contracts\CompletionMessage` works inline and queued (resolved from the container, on the worker for a queued run). A `Closure` works inline only: `runQueued()` throws a `RuntimeException` before dispatch.
- It runs after the run, before the completion handlers, with the summary and `$summary->results` (empty unless you turned on `collectResults()`). A non-empty string becomes `BatchSummary::$message` and the notification **title**; the colour (success / warning / danger) and the failure-report actions are unchanged.
- The message replaces the **whole** title, for every outcome; the text below it, [why rows failed](ai-generate-action.md#completion-handlers), stays. The default title of a failed run reads "The batch run failed — X of Y records were not processed." (danger colour); your message replaces that too, so mention failures yourself when they matter:

  ```php
  fn (BatchSummary $summary) => $summary->failed > 0
      ? "{$summary->succeeded} proposals created, {$summary->failed} failed"
      : "{$summary->succeeded} proposals created"
  ```

  `$summary->status` (`BatchRunStatus`) and the `succeeded` / `failed` / `discarded` counts are all available. Return `null` to keep the default title for a given outcome.
- A `Stringable` (such as `str('...')`) is cast to a string. `null`, `''` or any other non-string return means no custom message. A message that throws is `report()`-ed and the default title is used; so is a class that is missing on the worker.
- On the queue the class name travels in the run's `meta`. `SolarisBatchRun::start()` always writes the `meta` keys `collect_results` and `completionMessage` (`false` / `null` when off); the finalizer relies on them, so create run rows only through `start()`.

### Field metadata

A reviewer, or your own code, often needs to know more than the value: did the AI copy it from
the source or make it up? `->fieldMetadata()` asks for that beside every field of every
generated row — the same per-field metadata [`AiFormAction`](ai-form-action.md#per-field-metadata)
has.

```php
use Statikbe\FilamentSolaris\Support\Metadata\Presets\ConfidenceMetadata;

AiGenerator::make()
    ->prompt('Turn each line into a user.')
    ->forModel(User::class)
    ->only(['name', 'email'])
    ->inputRows(Rows::from($lines))
    ->resultsTo(Create::records())
    ->fieldMetadata()                         // no argument: EvidenceMetadata (verbatim / derived)
    // ->fieldMetadata(ConfidenceMetadata::make(reasoning: true))
    // ->fieldMetadata(fn (JsonSchemaTypeFactory $s) => ['source' => $s->string()->required()])
    // ->fieldMetadataInstructions('evidence: "verbatim" only when …')
    ->runInline();
```

- **Nothing is on by default.** Without the call no metadata is asked; `->fieldMetadata(null)`
  turns it off again. Any preset, your own `FieldMetadata` class or a closure returning the keys
  works, as on `AiFormAction`. `->fieldMetadataInstructions()` (a string, or a closure receiving
  the run's `$userInput` array) overrides the preset's own prompt instructions.
- **The schema.** Every field of a row is sent as a `{value, ...metadata}` envelope: the row's
  properties of a one-call-per-row or from-scratch call, the properties inside `records[].items`
  of a batched call. The row identifier (`_index`, the primary key, `_row` on a refine turn) is
  never wrapped. The prompt gets the metadata instructions appended.
- **Unwrapped first.** Each returned record is unwrapped before anything else sees it:
  reconciliation, sanitizers, writes and handlers get the plain values.
- **A required field without a value fails the row.** A malformed envelope (null, not an
  object, no `value`) becomes a null value; a required field (a non-nullable `forModel()` column,
  or a `->required()` key of your `->schema()`) whose value is null fails the row with
  `incomplete answer: missing <field>` — a problem in the failure report, a failed row in a
  review. The evidence preset tells the AI to return null for a value it cannot support from
  the source, so on an import that is the point: the row is not written with a guess. A nullable
  field may be null.
- **Where the metadata goes.** A handler gets it on [`RowResult->metadata`](#send-results-to-your-code-handleusing--handlebulk),
  an `afterWritten()` hook on [`WrittenRecord->metadata`](#act-on-what-was-written-afterwritten--afterchunkwritten)
  (field => keys; a field whose envelope was malformed has none). Solaris never stores it after
  the write (a staged row keeps it only until the review is approved or discarded): keep it there if you need it ([Keep the metadata](#keep-the-metadata)).
- **Review.** Staging and refine turns send the same wrapped schema. A staged row holds the plain
  values in `proposed` and the metadata in `metadata` (`null` for a failed row, or without
  metadata); a refine turn replaces the metadata of the rows it revises. On approve the staged
  metadata reaches `WrittenRecord->metadata` / `RowResult->metadata` as on a direct run. The
  review shows it: see [AiGenerateAction › Review before writing](ai-generate-action.md#field-metadata-in-the-review).
  It reads the metadata class from the run's stored config, so a closure metadata gets no badges
  and no Needs attention tab.
- **Needs attention.** `FieldMetadata::needsAttention(array $metadata): bool` decides which fields
  the review's Needs attention tab flags; it defaults to `! startsSelected($metadata)` (evidence
  *Derived*, confidence *Low*/*Medium*). Override it in your own `FieldMetadata`.
- **The queue.** A `FieldMetadata` class (a preset, your own) travels to the worker and is
  rebuilt with a staged run (`stageQueued()`, `fromStagedRun()`); the instructions are resolved
  at dispatch. A closure metadata cannot reach a worker: `runQueued()` throws a
  `RuntimeException` and `stageQueued()` an `InvalidArgumentException`, unless a
  [`reviewUsing()` configurator](#configurators-reviewusing) restores it with `->fieldMetadata(...)`.
- **Single calls** (no `resultsTo()`) are not wrapped: the setting applies to runs only.

#### Keep the metadata

Solaris does not keep metadata after the write. To keep it, store it in an `afterWritten()` hook
(or in your handler, from `RowResult->metadata`):

```php
use Statikbe\FilamentSolaris\Contracts\AfterWritten;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

class StoreFieldEvidence implements AfterWritten
{
    public function handle(WrittenRecord $record): void
    {
        foreach ($record->metadata as $field => $metadata) {
            FieldEvidence::create([
                'user_id' => $record->model->getKey(),
                'field' => $field,
                'evidence' => $metadata['evidence'] ?? null,
            ]);
        }
    }
}

$generator
    ->fieldMetadata()
    ->resultsTo(Create::records()->afterWritten(StoreFieldEvidence::class));
```

A class hook works inline and on the queue. Rows that failed, or that a reviewer excluded, are
not written, so their metadata goes nowhere.

### Mistakes that throw

All are `InvalidArgumentException`s, except the `runQueued()` closure guards (closure sanitizer, closure write hook, closure handler or closure `retryWhen` without a configurator; a closure `completionMessage()` always), which are `RuntimeException`s thrown before dispatch. All throw before any AI call (the first two, plus `perCall()` /
`Rows::generate()` below 1 and the `Handle::using()` / `Handle::bulk()` class validation, at the setter or construction itself):

- `resultsTo()` or `inputRows()` called twice: a run has one destination and one set of rows.
- `inputRows()` without `resultsTo()`: the rows have nowhere to go.
- `resultsTo(Create|Update)` without `forModel()`; `resultsTo(Handle)` without `forModel()` or `->schema()`.
- `Update::records()` without `Rows::from()`.
- `forModel()` and `->schema()` both set (on any run, not only a single call).
- `conversational()` combined with `inputRows()` or a destination.
- `runInline(Inline::make())` on a single call (no `resultsTo()`).
- `runQueued()` without a `Create` / `Update` / `Handle` destination.
- `Handle::using()` / `Handle::bulk()` with a class that does not implement `RowHandler` / `ChunkHandler`.
- `completionMessage()` with a class that does not implement `CompletionMessage`; `runQueued()` with a closure `completionMessage()` (a `RuntimeException`, with or without a configurator).
- `runQueued()` without a `->reviewUsing()` configurator and with a closure sanitizer, closure write hook, closure handler, closure `retryWhen` or closure `fieldMetadata()` (a `RuntimeException`, not an `InvalidArgumentException`).
- `reviewUsing()` with a class that does not implement `StagedRunConfigurator`.
- `runData()` with anything but plain values (at the setter), or on a single call (no `resultsTo()`).
- `Create::records()->fixedAttributes()` with anything but plain values, backed enums and dates (at the setter), or with a key that is not a column of the model's table.
- `stageInline()` with fixed attributes, when the generator's config cannot be stored.
- `stageQueued()`, and `runQueued()` with a configurator, when the generator's config cannot be stored (see [What can't be rebuilt](#what-cant-be-rebuilt)).
- `perCall()` or `Rows::generate()` below 1.
- `onePerCall()` after an explicit `perCall()`.

## Review before writing

A batch run can be staged instead of written: the rows are generated as usual but stored for review, the AI revises the rows a reviewer commented on, and only an approve writes them. This is the engine behind [`AiGenerateAction::withPreview()`](ai-generate-action.md#review-before-writing); the calls below work without Filament too. Runs can also be staged on the queue, reviewed on the plugin's review page, and shared with colleagues through a [configurator](#configurators-reviewusing).

```php
$generator = fn () => AiGenerator::make()
    ->prompt('Normalise each company row.')
    ->forModel(Company::class)
    ->inputRows(Rows::from($rows)->perCall(20))
    ->resultsTo(Create::records())
    ->forUser($user);

$options = Inline::make()->retries(2)->onCompletion([NotifyTheTeam::class]);

$run = $generator()->stageInline($options);   // a Staged SolarisBatchRun; nothing written

$run->stagedRecords()->where('position', 3)->first()
    ->addDraftComment('Wrong company: this is Acme Belgium.');

$generator()->refine($run, 'Use the legal names.', $options);  // one review turn
$summary = $generator()->commit($run, $options);                 // BatchSummary; rows written
// or: $generator()->discard($run);
```

| Call | What it does |
|---|---|
| `stageInline(?Inline $options = null): SolarisBatchRun` | Runs like `runInline()` (the same rows, chunks, prompts, retries, sanitizers, one call per row, from scratch) but writes nothing. Every generated row, and every failed one with its reason, becomes a `SolarisStagedRecord`. The run is always tracked, whatever `Inline::track()` says, and ends `Staged`. No completion handler, notification or collected result runs yet. Needs `resultsTo()`: a single call has no rows to review. If staging throws, the run is marked `Failed` and the exception is rethrown. When **every** row failed with an error (`is_error`: an AI call that threw — out of credits, bad key, provider down), there is nothing to review: the run is marked `Failed` and a `BatchGenerationException` carrying the first error is thrown. Rows the AI itself put in `failed` are still staged for review. |
| `refine(SolarisBatchRun $run, ?string $message = null, ?Inline $options = null): SolarisBatchRun` | One review turn. It sends the general message and every non-excluded row with a draft comment, in chunks of the staging call size, through the run's laravel/ai conversation. Each row goes in a `## Records` block as `_row`, `_input`, its current values, `_reason` (failed rows only), `_edited` (the fields a reviewer [edited by hand](ai-generate-action.md#editing-rows-by-hand), which the AI is told to keep) and `_comment`. Returned rows are sanitized, merged over their values and become ready; rows in `failed` get the AI's reason; each comment moves to the row's history. `$options` brings the AI-call retries. A failing AI call throws; chunks already applied stay applied and the rest keep their drafts. |
| `refineAll(SolarisBatchRun $run, array $rowIds, string $message, ?Inline $options = null): SolarisBatchRun` | A refine turn that applies one message to the given rows (the review's [Apply to all rows](ai-generate-action.md#applying-guidance-to-all-rows)). Every given row that belongs to the run and is not excluded is sent with the message as its `_comment` (after its draft, when it has one); the message is not sent again as the general message. Ids of other runs, excluded rows and non-ids are ignored, so client-supplied ids are safe. Otherwise a normal `refine()` turn; each sent row's history entry gets `scope: all`. A blank message, or no row left to send, throws `StagedRunException::nothingToApply()`. |
| `stageQueued(?Queued $options = null): SolarisBatchRun` | Stages on the queue: see [Queued staging and approve](#queued-staging-and-approve). |
| `commit(SolarisBatchRun $run, ?Inline $options = null): BatchSummary\|SolarisBatchRun` | Writes every ready, non-excluded row through the destination: write hooks, handler retries, collected results, problems, completion message, completion handlers and notification, as on a normal run. Still-failed rows are failures; excluded rows are skipped. No AI call is made, and the staged values are written as stored. A run staged inline is written inline and `commit()` returns a `BatchSummary`; a run staged with `stageQueued()` is written on the queue and `commit()` returns the run (see below). The staged rows are deleted chunk by chunk as they are written, and the run ends `Completed`; if the commit throws it ends `Failed` and keeps only the rows it did not write. `$options` brings the completion handlers, failure report and completion message; without it the handlers stored at staging apply. |
| `discard(SolarisBatchRun $run): void` | Writes nothing, deletes the staged rows and the run's [files](#files-of-a-staged-run), and ends the run `Discarded` with `finished_at` set. |

**Pass the same `Inline` to the inline calls, and call each on a generator configured like the one that staged the run** (prompt, schema, destination, sanitizers, provider, tools, per-call size). Nothing is kept in memory between the calls; each rebuilds what it needs from the generator and the run. [Run data](#your-own-data-rundata) and [fixed attributes](#fixed-attributes-createrecords-fixedattributes) are the exception: `refine()` and `commit()` use what the run started with, never what the generator you call them on has. A closure completion message is not stored on the run, so it only applies when `commit()` gets it (a class one is also stored, for `stagedRunOptions()`). `refine()` and `commit()` do not use the source rows themselves, only their per-call size, context columns and per-row file resolver, so `Rows::from([])->perCall(20)` is enough there. Without the original code at hand (a review page, a queue worker), rebuild the generator from the run instead: [`AiGenerator::fromStagedRun($run)`](#rebuilding-from-the-run-fromstagedrun) with [`AiGenerator::stagedRunOptions($run)`](#rebuilding-from-the-run-fromstagedrun).

> **Breaking (since spec 59):** `commit()` returns `BatchSummary|SolarisBatchRun`. Code that reads `->succeeded` on its result must check the type: a queued-staged run returns the `SolarisBatchRun`.

### Field labels in the review: `fieldLabels()`

```php
AiGenerator::make()->fieldLabels(['text' => 'Word', 'answer' => 'Written as'])
```

The review shows these instead of headings made from the field names. The AI never sees them. They are
stored with the run when it is staged. See
[AiGenerateAction › Field labels](ai-generate-action.md#field-labels--fieldlabels).

### Files of a staged run

`stageInline()` and `stageQueued()` store each upload (and every other base64 file) of `->attachments()` once, on the [review disk](configuration.md#review-files), before the first AI call. The config, the jobs and the AI calls then use that copy (`Laravel\Ai\Files\StoredImage`, `StoredDocument`, …). Runs without a review are not changed, and neither are per-row files.

- Files already on a disk, remote files and provider files stay as they are.
- Provider options and headers you set on an upload are lost when it is stored.
- A local file (`Image::fromPath()`, …) among the attachments means none of the run's files are kept in its config: the review shows no files, and a [configurator](#configurators-reviewusing) has to restore them.
- The copies are deleted when the review is approved (once writing ended, also when it failed) or discarded, when staging fails or finds nothing, and when the run is pruned or deleted with `$run->delete()`. They are also deleted when a database transaction around the staging rolls back.

**Refine turns** send the run's files with the first call of the conversation; laravel/ai repeats them from the history. They are sent again once that message drops out of the 50 messages (25 calls) a call includes, and with every call when there is no acting user. `refine()` takes the files from the run's config, so the generator you call it on doesn't need them.

**Known limits:**

- A stored file has no type of its own: the disk tells it. A disk that looks at the contents can take an `.m4a` with a generic MP4 header for `video/mp4`, and the AI then gets it as such.
- A file that is missing from the disk shows "No longer available", and a refine turn that has to send it fails. The usual cause is a `local` disk that web servers and workers don't share.

### Ownership

- `refine()`, `commit()` and `discard()` first call `$run->ensureActingUser()` with `->forUser()`'s user, or else the signed-in user. It applies the run's access policy, `SolarisBatchRun::canReview($user)`:
  - **Without a configurator**, a run staged for a user can only be acted on as that user; anyone else gets `StagedRunException::notOwner()`. A headless caller acts for the owner with `->forUser($owner)`.
  - **With a [configurator](#configurators-reviewusing)**, its `canReview()` decides entirely; the stager is not let in automatically, so a typical implementation includes them. See [Who may review](#who-may-review-canreview).
- A run staged without a user (headless, nobody signed in, no `forUser()`) has no owner: without a configurator anyone can refine, commit or discard it through this API, and the review UI refuses it. With a configurator a headless call without a user may act on it, and a signed-in user is asked through `canReview()`, in the UI too.
- The refine conversation is a laravel/ai conversation; its id is stored on the run (`conversation_id`). Its participant is the acting user (`forUser()` or the signed-in user), so a colleague continues the run's single conversation with their turns attributed to them; whoever refines first starts it. A refine is stateless (no conversation is stored) only when nobody acts as a user. Run laravel/ai's conversation migrations.

### Exceptions

`Statikbe\FilamentSolaris\Exceptions\StagedRunException` (a `RuntimeException`) carries a translated message that can be shown to the user as is:

- `notStaged($run)`: the run is not (or no longer) `Staged`. A second approve or discard (another tab, a double click) gets this too: the run is claimed with one conditional update, so its rows are never written twice. A refine whose run was approved or discarded while the AI answered gets it as well, and its answer is not applied.
- `notOwner()`: the access policy refuses the acting user (not the run's user, or refused by the configurator's `canReview()`).
- `notReviewable()`: the review UI was asked to review a run without a user and without a configurator (`SolarisBatchRun::ensureReviewer()`).
- `otherTenant()`: the review UI was asked to review a run staged in another Filament tenant (or with a tenant on a panel without tenancy, or the other way round). Its message is the generic "no longer exists" text, so it reveals nothing about the run.
- `nothingToRefine()`: `refine()` found no non-excluded row with a draft comment. A general message alone is refused.
- `nothingToApply()`: `refineAll()` got a blank message, or none of the given rows can be sent.

Configuration mistakes throw an `InvalidArgumentException` and leave the run as it was: `stageInline()` or `commit()` without `resultsTo()`, and `refine()` without `forModel()` or `->schema()`.

A run with fixed attributes keeps them in its encrypted config only. When that config can't be read any more, `refine()` and `commit()` throw a `StagedRunException` rather than write rows without them: discard the run and start again. Run data is then read from `meta.runData`.

### Run and staged rows

Review adds three `BatchRunStatus` cases: `Staging` (a queued staging still running), `Staged` (rows awaiting review; `finished_at` stays null) and `Discarded`. The run's `meta` holds:

- `staging.columns`: the response schema's field names, in order. They are the review table's columns.
- `staging.source_types`: the morph classes of the model source rows. A commit only re-fetches models of these types or of the generator's `forModel()` class.
- `staging.turn`: the number of the last review turn.
- `staging.calls_with_files`: the number of refine calls made since the run's files were last sent, that call included.
- `staging.mode`: `queued` for a run staged with `stageQueued()` (absent for inline staging); it decides how the run is approved. `staging.committing` is set while a queued approve is being written.
- `review`: what the review page and the queue need to rebuild the generator: `config` (the generator's config, encrypted with the app key), plus plain hints `configurator`, `restore`, `blockers` and `tenant`. The hints only let the Reviews index pre-filter, so changing them can only narrow what is listed: every decision is taken on the encrypted copy, and a configurator or tenant hint that differs from it refuses everyone (see [Who may review](#who-may-review-canreview)).
- `staged_total`: set on commit, the run's original row count. `total` then becomes the number of rows the commit wrote or failed (the non-excluded ones), so `succeeded + failed = total`.
- `userInput`, `completionHandlers`: as on any tracked run; refine and commit fall back to them when the generator has none.
- `runData`: the run's [own data](#your-own-data-rundata), only when there is any.
- `staging.fixed_attributes`: `true` for a run with [fixed attributes](#fixed-attributes-createrecords-fixedattributes).
- `staging.labels`: the [field labels](#field-labels-in-the-review-fieldlabels), only when there are any.
- `failure_reasons`: the different errors its rows failed with (at most 5 of each kind), for the notification and the failure log. An approve moves those of the staging to `staging_failure_reasons`.
- `review_files`: the disk and directory the run's [files](#files-of-a-staged-run) were stored in. It is removed once they are deleted.

`$run->stagedRecords()` returns `SolarisStagedRecord`s (table `batch_tracking.database.tables.staged_records`):

| Column | |
|---|---|
| `id` | the run-wide row id, sent as `_row` in a refine turn |
| `position` | the source row's position in the run (unique per run; failures without a source row come after the rows) |
| `source` | the input row as the prompt showed it: an array row as given, a model's context columns, `null` from scratch |
| `source_type`, `source_key` | a model row's morph class and key, set only by the staging writer. `_model` / `_key` keys in an array row are dropped |
| `proposed` | the generated values, sanitized: what an approve writes |
| `metadata` | each field's metadata with [`->fieldMetadata()`](#field-metadata) on, `null` otherwise or for a failed row |
| `edited_fields` | the fields a reviewer edited by hand (kept on refine turns, sent as `_edited`) |
| `status` | `StagedRecordStatus`: `Ready`, `Failed` or `Excluded` |
| `reason` | why the row failed |
| `is_error` | the reason is a caught exception's message (an AI call, attachments or staging error), not the AI's own reason; `displayReason()` shows a generic text for it unless `app.debug` is on |
| `draft_comment` | the reviewer's comment for the next turn |
| `comments` | the sent comments: `text`, `sent_at`, `turn`, `outcome` (`updated` / `failed` / `no_response`), `changed` fields, `reason` for a failed outcome, and `scope: all` for a [`refineAll()`](#review-before-writing) message |
| `edits` | the hand edits: `user_id`, `user_name`, `edited_at`, `changes` (field => [old, new]), and `fixed` / `reason` when an edit completed a failed row. `history()` merges `comments` and `edits` in time order |
| `changed_in_turn` | the last turn that changed the row; compare it with `meta.staging.turn` |

The helpers are shared with the review UI: `history()`, `addDraftComment(string $text)` (appends on a new line; blank text is ignored), `clearDraftComment()`, `hasDraftComment()`, `exclude()`, `include()` (back to `Failed` when the row has a reason, `Ready` otherwise), `isExcluded()` and `sourceIdentity()`. Each one saves the row and touches the run, so staged pruning measures the last activity. A query-builder mass update does not touch the run: call `$run->touch()` after one. `exclude()` and `include()` only change a row while its run is `Staged`, checked in the same `UPDATE` (`SolarisStagedRecord::whereRunStaged($query)`): once an approve has claimed the run they leave the row as it is and refresh it, so the rows an approve writes cannot change under it. Wrap your own mass updates in the same helper.

On commit:

- A model row is re-fetched by `source_type` / `source_key`. A row whose model is gone fails with `source record no longer exists`; a type that is not allowed fails with `source type not allowed`.
- Rows go in chunks of the staging call size over the non-excluded rows, so the chunks a `Handle::bulk()` handler gets shift when rows are excluded. Each row keeps its staged `position` as its run-wide index.
- A `Handle` handler over array rows does not see their `_model` / `_key` keys (a live run still passes them).
- A one-call-per-row `Handle` run resolves its per-row files again.
- Each chunk's staged rows are deleted once that chunk is written and recorded. A commit that throws midway ends `Failed` and keeps exactly the rows it did not write (the chunk that threw, later chunks and excluded rows), so you can see what is left; the written rows show in the run's counts, problems and collected results, not in the staging table.

### Queued staging and approve

`stageQueued()` stages a big run on the queue instead of in the request:

```php
use Statikbe\FilamentSolaris\Generation\Queued;

$run = AiGenerator::make()
    ->prompt('Normalise each company row.')
    ->forModel(Company::class)
    ->inputRows(Rows::from($rows)->perCall(20))
    ->resultsTo(Create::records())
    ->forUser($user)
    ->stageQueued(Queued::on('imports')->retries(2)->onCompletion([NotifyTheTeam::class]));

// $run->status === BatchRunStatus::Staging
```

- **Staging.** The same jobs as [`runQueued()`](#run-queued) (chunks, one job per row, from scratch; queue, connection, throttle and AI-call retries), but every job rebuilds the generator from the run with [`fromStagedRun()`](#rebuilding-from-the-run-fromstagedrun) and stages its rows instead of writing them, at run-wide positions. The prompts are rendered in the request, as for `runQueued()`.
- **Ready.** When the last job is done the run is `Staged`, and the user who staged it gets a "Your review is ready: N rows to review (, M failed)" database notification with a link to the [review page](configuration.md#review-pages) (see `StagedRunReviewUrl` there). No completion handler runs and no `SolarisBatchCompleted` event is fired yet: they wait for the approve.
- **Failed.** A job that fails, a cancelled batch, or a run whose every staged row failed with an error (as `stageInline()`), ends the run `Failed` with the "Preparing the review failed" notification, which says [why](ai-generate-action.md#completion-handlers), and, unless the failure report is off, the CSV / XLSX failure report; the rows the AI failed on are copied into its problems. `SolarisBatchCompleted` is fired with `Failed`.
- **Stuck.** An approve, or a `stageInline()`, whose process was killed stays `Processing`. A run whose batch never finishes (a worker killed hard before the batch's `finally` hook, a queue that is not worked) stays `Staging`, and the Reviews index and its review page keep polling while it is listed. If such a run has [files](#files-of-a-staged-run), `--staged-days` prunes it once it was idle for that long (each finished job counts as activity). Without files neither window touches it: find such runs by age (`status` is `staging` or `processing`, an old `updated_at`) and delete them with `$run->delete()` (their staged rows cascade), or end them with `$run->markCompleted(BatchRunStatus::Failed)` so `--days` prunes them. Don't delete them with a bulk query: that leaves their [files](#files-of-a-staged-run) on the disk.
- **Notifications** go only to the run's user (a run without one logs a warning) and follow `batch_tracking.review.notify` (default `true`), independent of `completion.notify`. See [Configuration › Review pages](configuration.md#review-pages).
- **Rejected before any run row, dispatch or AI call** with an `InvalidArgumentException`: no `resultsTo()`, an invalid run (as for `runQueued()`), a generator that [cannot be rebuilt](#what-cant-be-rebuilt) from its stored config (a closure, tools or local files without a configurator, or a blocker), and a config that cannot be stored.

**Approve runs the way the run was staged.** `commit()` on a queued-staged run writes on the queue and returns the run:

```php
$result = AiGenerator::fromStagedRun($run)->forUser($reviewer)->commit($run, AiGenerator::stagedRunOptions($run));

$result instanceof SolarisBatchRun;  // Processing (already finished on the sync queue)
```

1. **Before the claim** a closure completion message is refused, and the generator is rebuilt once from the run as the workers will: a configurator that throws, a failed [restore check](#what-the-restore-check-checks) or a changed config leaves the run `Staged` with nothing dispatched.
2. The run is claimed (`Staged` → `Processing`, `meta.staging.committing`), the non-excluded rows are fixed, and `CommitStagedChunkJob`s write them through the real destination in chunks of the staging call size (at most 100 rows per job), on the queue and connection the run was staged with, followed by the usual `FinalizeRun`. The same rules as an inline approve apply: claim once, source-type allow-list, model re-fetch, no second sanitize pass, staged position as the row's index.
3. Each job rebuilds the generator with `fromStagedRun()` (so the configurator restores handlers, hooks and tools), writes its rows, records counts, problems and collected results, and deletes the staged rows of every chunk it wrote. A job that throws records its unwritten rows as `job failed: …` (the exception's message, flagged `is_error`: the [review page](configuration.md#review-pages) shows such reasons as a generic message unless `app.debug` is on, while the failure report keeps them).
4. `FinalizeRun` completes the run as for any queued run: status, `SolarisBatchCompleted`, collected results, completion message and completion handlers (the usual notification and failure report). The claim records the approving user in `meta.staging.approved_by`; the default `NotifyOnBatchCompletion` sends its database notification to the run's user **and** to that approver (once when they are the same; to the approver alone on a run without a user), so a colleague who approved hears how the writing ended. The failure-report download links go only to the run's user: the approver's copy has the same summary without them (the report holds raw error details). On `Completed` the excluded rows are deleted; on `Failed` the unwritten rows stay staged.

`CommitStagedChunkJob` runs once (`tries = 1`) with a 60-second timeout (`CommitStagedChunkJob::TIMEOUT_SECONDS`); keep the connection's `retry_after` above it (90 by default), or a duplicate could write the same rows. A very slow handler with long retry backoff can exceed the timeout: the job then fails and its rows stay staged. A worker killed hard (out of memory, SIGKILL) leaves its rows uncounted; the run still ends `Failed`. Refine is always inline, also for a queued-staged run.

### Configurators: `reviewUsing()`

The review page and the queue have no access to the code that built the generator. They rebuild it from a config stored on the run at staging (encrypted with the app key): the resolved prompt, the schema, the destination with class handlers and hooks, run data, fixed attributes, class sanitizers, provider, model, timeout, generation options, run-level files and the rows mode. Everything that does not serialise (closures, tools) is restored by a configurator you register with `->reviewUsing()`:

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\WrittenRecord;

class CompanyImportReview implements StagedRunConfigurator
{
    public function configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator
    {
        return $generator
            ->tools([new LookupVat])
            ->sanitizeField('notes', fn (string $value): string => strip_tags($value))
            // The destination had a closure hook, so the stored config left it out: set it whole.
            ->resultsTo(Create::records()->afterWritten(fn (WrittenRecord $record) => CompanyImported::dispatch($record->model)));
    }

    public function canReview(Authenticatable $user, SolarisBatchRun $run): bool
    {
        return (string) $user->getAuthIdentifier() === $run->user_id   // the stager
            || $user->can('review-company-imports');                    // and the import team
    }
}

AiGenerator::make()
    // ... the same generator as above, with its closures and tools ...
    ->reviewUsing(CompanyImportReview::class)
    ->stageQueued();
```

- `configure()` gets the rebuilt generator and returns it (or the same generator, configured further). It must restore every closure and the tools the original had: a closure prompt over the rows, closure sanitizers, a closure handler or `retryWhen`, closure write hooks, tools and local attachments. When the destination held a closure (a closure handler, `retryWhen` or write hook), the stored config leaves the whole destination out, and `configure()` sets it again with `->resultsTo()`. It does not have to set run data or fixed attributes: the run's own are used. It runs on every rebuild: each queue job, each review page request that acts on the run, and the probe before a queued approve. The configurator is resolved from the container.
- `canReview()` decides who may review the run (see the next section). A typical implementation includes the stager.
- `reviewUsing()` throws an `InvalidArgumentException` for a class that does not implement `StagedRunConfigurator`. The configurator is stored inside the encrypted config (with a plain hint for the Reviews index), so it cannot be swapped on the run.
- The same configurator restores the tools and closures of a plain [`runQueued()`](#run-queued) run.

#### Who may review: `canReview()`

- **With a configurator** its `canReview($user, $run)` decides, everywhere the review is reachable: the Reviews index, the review page, refine, approve and discard, including the headless calls. The stager is not let in automatically.
- **Without one** only the user who staged the run may (spec 59's rule).
- `canReview()` runs on every request: each Livewire request of the review page, each render (and poll) of the Reviews index for every candidate run, and each request for one of the run's files. It is not cached, so the answer is never stale; keep it cheap.
- The route that serves the files is outside your panels. Use the `$user` and `$run` arguments there: the run's tenant and the user's guard (as the default guard) are set, `Filament::getCurrentPanel()` is not, and no `TenantSet` event fires. The same goes for the user's `canAccessTenant()`, which this route calls too.
- Runs without a user (staged by a command or a job) reach `canReview()` as well, with `$run->user_id === null`: with a configurator they are reviewable in the UI by whoever it allows (a headless queued import reviewed by a team). Without a configurator the UI refuses them.
- It **fails closed**: when the run's meta names a configurator but the encrypted config is missing, cannot be decrypted, was stored for another run, or names a different configurator, everyone is refused, the stager included. Only a run whose meta names no configurator falls back to stager-only when its config cannot be read.
- The review UI also checks the Filament tenant: see [Configuration › Tenancy](configuration.md#tenancy).

#### Rebuilding from the run: `fromStagedRun()`

```php
$generator = AiGenerator::fromStagedRun($run);   // the config, then the configurator's configure()
$options = AiGenerator::stagedRunOptions($run);  // retries, completion handlers, failure report, completion message class

$generator->forUser($reviewer)->refine($run, 'Use the legal names.', $options);
```

- Call it on the base `AiGenerator`, not on a [reusable subclass](#reusable-generators) whose `setUp()` sets the destination or rows: the rebuild sets them too, and a second `resultsTo()` / `inputRows()` throws. The configurator must return an instance of the class it was called on.
- `stagedRunOptions()` rebuilds the `Inline` options of the run: AI-call retries and backoff, completion handlers, the failure report switch and a class completion message.
- Not restored: the acting user (call `->forUser()` headless; otherwise the signed-in user acts) and the Livewire component.
- **Frozen at staging:** a string prompt is stored as is, a View is stored rendered, and a from-scratch closure prompt is called at staging (more than once: to check, to store and to send) and stored as text. Refines use that text, even when the view or the closure has changed since. The provider and model are stored resolved (config defaults filled in), so an `AiCallDescriptor` shows the actual provider instead of `null`.
- It throws an `InvalidArgumentException` when the run has no stored config, its config cannot be decrypted or belongs to another run, the meta's configurator differs from the stored one, the run needs a configurator it has not got, a blocker makes it impossible, or the configurator does not restore the destination; an `UnexpectedValueException` when the stored value is not a staging config or `configure()` returns another class. After `configure()` the rebuild also runs the restore check below.

#### What the restore check checks

After `configure()` every rebuild (review page, staging worker, approve probe and jobs, plain queued jobs) checks that the generator has back what the original had and the config could not carry. If not, it throws (`…::configure() did not restore … on run X; refusing to rebuild it without them`): a queue job then fails before its AI call or write, its rows are recorded as failed, and nothing is written; the review page refuses to act.

| Original had | Rebuilt generator must have |
|---|---|
| a closure sanitizer (default, or per field) | a sanitizer for that field (or a default one) again |
| a closure handler | a `Handle` destination |
| a closure `retryWhen` / `afterWritten` / `afterChunkWritten` | a `retryWhen` / `afterWritten` / `afterChunkWritten` again |
| tools | a non-empty tools list |
| a closure `fieldMetadata()` | a field metadata (any) |
| a closure prompt over the rows (not on plain queued runs: their prompts are rendered at dispatch) | a non-empty prompt |
| local attachments (not on plain queued runs) | some attachments |

It also refuses a configurator that changes the destination type: Create, Update, a per-row `Handle::using()` and a per-chunk `Handle::bulk()` must stay what the run was started with.

The check confirms **presence, not equivalence**. A configurator that restores a weaker sanitizer, or an empty one (`->sanitize([])`), passes; any attachment satisfies the attachments part. Restoring the same sanitizers is your responsibility.

#### What can't be rebuilt

These block a rebuild even with a configurator, so `stageQueued()` rejects them up front, and an inline-staged run that has one can only be reviewed in the action's overlay (the review page shows "Continue it from the action that started it"):

- a closure `completionMessage()`: use a class implementing `CompletionMessage`;
- per-row attachments on a `Handle` destination (`Rows::from()->onePerCall()->attachments(fn ...)` with `Handle`): the configurator cannot replace the rows;
- a config that cannot be stored: a sanitizer or schema object that does not serialise, or no application key.

**Rotating the app key.** The stored config is encrypted with `APP_KEY`. When you rotate it, keep the old key in `APP_PREVIOUS_KEYS` until the open reviews and queued runs are finished: a config that can no longer be decrypted makes the run unreviewable (refused to everyone when it has a configurator, stager-only otherwise, and not rebuildable either way), and the queue jobs that rebuild from it (staging, a queued approve, a queued run with a configurator) fail.

### Hosting the review component yourself

The review UI is a Livewire component, `Statikbe\FilamentSolaris\Livewire\ReviewStagedRun`, registered as `filament-solaris.review-staged-run`. `AiGenerateAction::withPreview()` shows it in an overlay, and the plugin's [review page](configuration.md#review-pages) hosts it for any run that can be [rebuilt from its config](#rebuilding-from-the-run-fromstagedrun). You can also put it on your own Livewire page, for example for a run you staged headlessly:

```blade
@livewire('filament-solaris.review-staged-run', ['runId' => $runId], key('review-'.$runId))
```

The component edits the rows itself, but it never builds a generator. For Submit review, Apply to all rows, Approve and Discard it dispatches `ReviewStagedRun::REQUESTED` (`solaris-review-requested`, with `runId`, `operation`, `message` and, for Apply to all rows, `rows`: the staged row ids). It refreshes when its host answers with `ReviewStagedRun::UPDATED` (`solaris-review-updated`, with `runId`, `operation` and `ok`). The `HostsStagedReview` trait makes a Livewire component that host:

```php
use Livewire\Component;
use Statikbe\FilamentSolaris\Livewire\Concerns\HostsStagedReview;

class ReviewCompanies extends Component
{
    use HostsStagedReview;

    public function mount(string $runId): void
    {
        $this->openStagedReview($runId); // binds this host to the run (a #[Locked] property)
    }

    protected function stagedReviewGenerator(SolarisBatchRun $run): AiGenerator
    {
        return AiGenerator::make()
            ->prompt('Normalise each company row.')
            ->forModel(Company::class)
            ->inputRows(Rows::from([])->perCall(20))
            ->resultsTo(Create::records());
    }

    protected function stagedReviewOptions(SolarisBatchRun $run): ?Inline
    {
        return Inline::make()->retries(2)->onCompletion([NotifyTheTeam::class]);
    }
}
```

- Call `openStagedReview($runId)` when the review opens. By default the host only handles that run, and, when `stagedReviewActionName()` returns a name, only a run staged under that action name. Other requests are ignored silently. A host that reviews several runs overrides `hostsStagedReview($run)`.
- `stagedReviewHandled($runId, $operation, $ok)` is a hook, for example to close your modal after an approve.
- The trait resolves the operation with `ReviewOperation::tryFrom($operation)` (an unknown operation, or a run it does not host, is ignored silently) and calls `->handle($runId, fn (SolarisBatchRun $run) => …, $message, $options, $rows)` (`ReviewOperation::Refine`, `RefineAll`, `Commit` or `Discard`; `RefineAll` calls `refineAll()` with the row ids, which the generator re-checks against the run). `handle()` loads the run and checks the signed-in user with `ensureReviewer()` (the run's [access policy](#who-may-review-canreview) and tenant; a guest, and a run without a user and without a configurator, are refused) **before** your generator closure runs. A host that rebuilds from the run returns `AiGenerator::fromStagedRun($run)` from its generator closure and `AiGenerator::stagedRunOptions($run)` as its options. It then performs the operation and shows a notification: the translated message for a `StagedRunException`, or a generic failure title for anything else (the exception is reported, and its message is shown only with `app.debug`). Call `handle()` directly to build your own host.
- The component checks `ensureReviewer()` itself on mount and on every later request (403 otherwise).

## Headless end to end

The pieces above, put together outside Filament. Nothing here needs a panel: notifications go
to the run's user (`forUser()`) when there is one, and the outcome is on the run row and the
`SolarisBatch*` events.

**A command that enriches records on the queue.**

```php
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;

class DescribeProducts extends Command
{
    protected $signature = 'products:describe';

    public function handle(): void
    {
        $run = AiGenerator::make()
            ->prompt('Write a short description for each product.')
            ->forModel(Product::class)
            ->only(['description'])
            ->sanitize(new StripTagsSanitizer)
            ->eventSource('products:describe')
            ->inputRows(Rows::from(Product::query()->whereNull('description'))
                ->perCall(25)
                ->context(['name', 'category']))
            ->resultsTo(Update::records())
            ->runQueued(Queued::on('ai')->retries(2)->throttle(perMinute: 20));

        $this->info("Run {$run->id} dispatched.");
    }
}

// Later, or in a listener:
Event::listen(fn (SolarisBatchCompleted $event) => logger()->info(
    "Run {$event->runId}: {$event->succeeded} written, {$event->failed} failed ({$event->status->value})",
));
```

The run row (`SolarisBatchRun::find($id)`) carries `status`, `succeeded`, `failed` and `total`;
its problems are in `solaris_batch_problems`. Run the same generator with `runInline()` (and
`Inline::make()->track()` to keep a run row) when it is small enough for the request.

**A review flow behind your own endpoints.** Stage once, then rebuild the generator from the run
for every later request, acting as the signed-in user:

```php
// POST /imports: stage, write nothing yet
$run = AiGenerator::make()
    ->prompt('Normalise each company row.')
    ->forModel(Company::class)
    ->inputRows(Rows::from($request->input('rows'))->perCall(20))
    ->resultsTo(Create::records())
    ->forUser($request->user())
    ->stageInline();              // or ->stageQueued() for a big import

// GET /imports/{run}: what to show
$run->stagedRecords()->orderBy('position')->get(['id', 'position', 'source', 'proposed', 'status', 'reason']);

// POST /imports/{run}/refine: comments per row, or one message for many rows
$generator = AiGenerator::fromStagedRun($run)->forUser($request->user());
$options = AiGenerator::stagedRunOptions($run);

$run->stagedRecords()->findOrFail($rowId)->addDraftComment($request->input('comment'));
$generator->refine($run, $request->input('message'), $options);
// or: $generator->refineAll($run, $request->input('row_ids'), $request->input('message'), $options);

// POST /imports/{run}/approve, or DELETE /imports/{run}
$result = AiGenerator::fromStagedRun($run)->forUser($request->user())->commit($run, AiGenerator::stagedRunOptions($run));
AiGenerator::fromStagedRun($run)->forUser($request->user())->discard($run);
```

`fromStagedRun()` needs a run whose generator [can be rebuilt](#what-cant-be-rebuilt) (use a
[configurator](#configurators-reviewusing) for closures and tools); otherwise build the generator
as at staging, as described under [Review before writing](#review-before-writing). Catch
`StagedRunException` to show its translated message (not the owner, already approved, nothing to
refine). To reuse the package's review UI instead, see
[Hosting the review component yourself](#hosting-the-review-component-yourself).

## Reusable generators

When the same generator runs from several places — an upload action, an intake listener,
a re-run button — define it once as a subclass and configure it in `setUp()`:

```php
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;

class InvoiceExtractor extends AiGenerator
{
    protected function setUp(): void
    {
        $this->prompt(view('prompts.invoice'))
            ->forModel(Invoice::class)
            ->resultsTo(Create::records())
            ->sanitize(new StripTagsSanitizer);
    }
}
```

Each call site then takes a fresh instance and adds what is specific to that run — here, the
invoice file the model extracts a new `Invoice` record from:

```php
InvoiceExtractor::make()->attachments([$file])->runInline();

// A call site can still override a default:
InvoiceExtractor::make()->provider('anthropic')->attachments([$file])->runInline();
```

`setUp()` runs however the instance is built — `new`, `make()`, or the container (so
type-hinting `InvoiceExtractor` in a job's `handle()` works too). Configure in `setUp()`, not
in the constructor; if you do override `__construct()`, call `parent::__construct()`.

### One instance per run

A generator is a mutable builder: every setter changes the instance. That is harmless as
long as each run gets its own instance.

- **Do:** `InvoiceExtractor::make()` per run, or `app()->bind(InvoiceExtractor::class, …)`.
- **Don't:** `app()->singleton(InvoiceExtractor::class, …)`, or a configured instance on a
  static or shared property.

Why: under `queue:work` or Octane the PHP process lives across many jobs or requests, and
so does a singleton. Per-run state — `attachments()`, `inputRows()`, `resultsTo()` —
set by one run stays on the instance. If the next run takes a path that does not set it,
the previous run's data (say, another customer's invoice) goes with the call.

Reusing an instance you do not change between runs is fine.

### `inputRows()` and `resultsTo()` in `setUp()`

`inputRows()` and `resultsTo()` can each be called once per generator. A `setUp()` that sets
either one therefore cannot be overridden by the caller: a second `->inputRows()` or
`->resultsTo()` at the call site throws. Leave per-run rows to the call site and keep only
the shared parts (prompt, model, sanitizers, and a destination that never varies) in `setUp()`.

## Testing

Fake a headless run with `AiGenerator::fake()`, `fakeEach()` or `fakeError()`. They answer inline runs and runs on
the `sync` queue, and the real prompt building, retries, sanitizing, writes and events still run. An action's fake
(`AiGenerateAction::fake()`) does not answer a headless run. A generator given `->eventSource($name, $class)` with a
Solaris action class counts as that action, so that action's fake answers it. See
[Testing › AiGenerator](testing.md#aigenerator-headless-runs) for the assertions and the reset trait.

The response is what the AI would return for that call:

| Call | Fake response |
|---|---|
| single call | the object: `['title' => 'Hi']` |
| batched `Create` (source rows or from scratch) | `['records' => [['_index' => 0, 'name' => 'A'], …], 'failed' => []]` |
| batched `Update` | the same envelope, each record keyed by the primary key: `['id' => 7, 'description' => '…']` |
| `onePerCall()` | the row's object; give one per row with `fakeEach()` |
| `refine()` / `refineAll()` | the envelope with `_row` (the staged row id): `['records' => [['_row' => $row->id, 'name' => 'A2']], 'failed' => []]` |

```php
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Testing\WithAiGeneratorFake;

uses(WithAiGeneratorFake::class);

it('enriches products on the queue', function () {
    config()->set('queue.default', 'sync');
    Sleep::fake();                                          // skip the retry backoff
    $a = Product::factory()->create(['name' => 'Rake']);

    AiGenerator::fakeEach([
        RateLimitedException::forProvider('openai', 429),   // thrown: the real retry runs
        ['records' => [['id' => $a->id, 'description' => 'A sturdy rake.']], 'failed' => []],
    ]);

    $this->artisan('products:describe')->assertSuccessful();

    expect($a->refresh()->description)->toBe('A sturdy rake.');
    AiGenerator::assertCalledTimes(2);
    AiGenerator::assertCalledWithRows(fn (array $rows): bool => $rows[0]['name'] === 'Rake');
});
```

`fakeError('…')` fails every call: a single call throws an `AiException`, a batch run's rows fail
with the message. An exhausted `fakeEach()` queue fails the call the same way and the test on
reset.
