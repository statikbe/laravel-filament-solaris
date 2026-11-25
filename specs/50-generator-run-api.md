# 50 — `AiGenerator` run API: input rows, result destinations, run options

> **Status:** Implemented (2026-11-25).
>
> **Deviations from the design:**
> - One existing action test was rewritten: `AiGenerateActionTrackingTest` "stashes userInput + resolved completion handlers in run meta" used to reflect into `makeBatchGenerator()` + `createTrackedRun()`; it now drives a real tracked run (reflection-calls the action's `executeRecordsLoop()`, the action has `->trackBatchRuns()`), then reads `SolarisBatchRun::sole()->meta`, with the same expected values.
> - `perCall(<1)` throws `InvalidArgumentException` (like `Rows::generate(<1)`).
> - Values are read from the `Rows` / destination / options objects at run time, so their setters work before or after `inputRows()` / `resultsTo()` / `runInline()`.
> - `AiGenerateAction` gives its own message when `->count()` resolves below 1.
>
> **Date:** 2026-11-24.
> **Context:** First implementation spec of [41](41-handler-terminal-and-agent-reuse.md) §4.6
> (mode-scoped configuration objects) and the start of roadmap step 1 in
> [`status.md`](status.md) ("terminal + config redesign"). Replaces [49](49-single-call-formodel-sanitize.md)'s
> batch-only guard. Later specs in the same arc: 51 (per-row collection + `afterWritten()`),
> 52 (`Handle` destinations + one call per row), 53 (retries, result collection, queue targeting).

---

## Why

`AiGenerator`'s fluent surface mixes setters for every mode: shared ones (prompt, schema,
provider…), batch-only ones (`sourceRecords()`, `count()`, `batchSize()`,
`promptContextColumns()`, `createRecords()`, `updateRecords()`, `trackBatchRuns()`,
`onCompletion()`, `withFailureReport()`) and single-call-only ones (`conversational()`).
Batch-only setters on a single call were silently ignored until spec 49 added a stopgap guard.
Spec 41's handler / fan-out work adds more mode-specific options (`tries`, `collectResults`,
queue targeting, throttle, completion message). Grouping them into objects, each answering one
question, makes invalid combinations impossible to write instead of guarded.

**A breaking change is accepted** (Sten, 2026-11-23): `AiGenerator` shipped in 0.4.0; two known
consumer projects need patching. `AiGenerateAction`'s public API does **not** change.

## The target API (whole arc)

Three questions, three objects, plus the shared fluent setters:

```php
AiGenerator::make()
    ->prompt('Propose a booking for this invoice.')
    ->forModel(InvoiceProposal::class)                          // shared
    ->inputRows(Rows::from($documents)                         // what goes in
        ->onePerCall()
        ->attachments(fn (StagedDocument $doc) => [$doc->pdf()]))
    ->resultsTo(Handle::using(CreateProposal::class)           // where results go
        ->tries(3)
        ->collectResults())
    ->runQueued(Queued::on('ai')->throttle(5)->track());       // how it runs
```

| Object | Constructors / methods | Built in |
|---|---|---|
| `Rows` | `Rows::from(iterable\|Builder $source)` → `->perCall(int $n = 10)`, `->context(array $columns)`, `->userInput(array)`; `Rows::generate(int $count)` → `->userInput(array)` only (see below) | **50** |
| | `->onePerCall()`, `->attachments(Closure $perRow)` (only with `onePerCall()`) | 52 |
| `Create` | `Create::records()` | **50** |
| | `->afterWritten(Closure)` receiving `WrittenRecord` | 51 |
| `Update` | `Update::records()` | **50** |
| | `->afterWritten(Closure)` | 51 |
| `Handle` | `Handle::using(class-string\|Closure)` — once per row, receives `RowResult`; `Handle::bulk(class-string\|Closure)` — once per chunk, receives `array<RowResult>` | 52 |
| | `->tries(int)`, `->backoff(...)`, `->collectResults()` | 53 |
| `Inline` | `Inline::make()`; `->track()`, `->onCompletion(array $handlers)`, `->failureReport(bool $attach = true)` | **50** |
| | `->completionMessage(Closure)` | 53 |
| `Queued` | `Queued::make()`; `->onCompletion(array)`, `->failureReport(bool = true)` (queued runs always track) | **50** |
| | `Queued::on(string $queue)`, `->connection(string)`, `->throttle(int)`, `->completionMessage(Closure)` | 53 |

Generator methods:

```php
public function inputRows(Rows $rows): static
public function resultsTo(Create|Update|Handle $destination): static   // Handle from spec 52
public function runInline(?Inline $options = null): GenerationResult|BatchSummary
public function runQueued(?Queued $options = null): SolarisBatchRun
```

Naming decisions (Sten, 2026-11-24): **`inputRows`** (the word on the method, the class stays
`Rows`); **`resultsTo`**, not `then` (`then` promises a chainable pipeline that does not exist)
nor `handleResults` (doubles "handle" with `Handle::using()`); **`Queued` / `Inline`**, not
`Queue` (collides with Laravel's `Queue` facade); **`Handle::bulk()`** for the per-chunk handler,
a second constructor on the same class rather than a separate class.

All value objects live in `Statikbe\FilamentSolaris\Generation\`, are `final`, built with a
static constructor and fluent `static`-returning setters, and hold plain data (closures allowed
where noted; queued-serialisability is enforced at `runQueued()` as today).

## What spec 50 builds

The new API **over existing behaviour only**: `inputRows(Rows::from|generate …->perCall()->context())`,
`resultsTo(Create::records() | Update::records())`, `runInline(Inline …)`, `runQueued(Queued …)`.
No new capability. Everything marked 51–53 above is out of scope here, but the classes and method
names are fixed now so later specs only add to them.

### Removed from `AiGenerator` (breaking)

| Removed | Replacement |
|---|---|
| `sourceRecords($rows)` | `->inputRows(Rows::from($rows))` |
| `count($n)` | `->inputRows(Rows::generate($n))` |
| `batchSize($n)` | `Rows::…->perCall($n)` |
| `promptContextColumns($cols)` | `Rows::…->context($cols)` |
| `userInput($input)` | `Rows::…->userInput($input)` |
| `createRecords()` | `->resultsTo(Create::records())` |
| `updateRecords()` | `->resultsTo(Update::records())` |
| `trackBatchRuns()` | `runInline(Inline::make()->track())` (queued always tracks) |
| `onCompletion($h)` | `Inline::make()->onCompletion($h)` / `Queued::make()->onCompletion($h)` |
| `withFailureReport($b)` | `Inline::make()->failureReport($b)` / `Queued::make()->failureReport($b)` |
| spec 49's batch-only guard (`guardBatchOnlySetters()`, `$batchOnlySet`) | gone — the mistake can no longer be written |

`userInput()` **moves onto `Rows`** (`Rows::…->userInput(array $input)`). It is only ever read by
the batch prompts (`BatchPromptBuilder::build()` / `::fromScratch()`); a single call never used it,
which is why spec 49 had to guard it. *(My call, from the builder check.)*

**`Rows::from()` and `Rows::generate()` return different types.** A from-scratch run is one AI
call (`runFromScratch()` calls the generator once), so per-call size and context columns mean
nothing there. `Rows::from()` returns a `SourceRows` (with `perCall()`, `context()`,
`userInput()`), `Rows::generate()` a `GeneratedRows` (with `userInput()` only); both extend the
abstract `Rows` that `inputRows()` accepts. The meaningless combination cannot be written.
`Rows::generate()` with a count below 1 throws `InvalidArgumentException` at construction.
*(My call.)*

**`Rows::from()` materialises a `Builder` eagerly** (`->get()`), exactly as `sourceRecords()`
does today — the tracked run's total and the queued dispatch depend on the count. No lazy
iteration in this spec.
Shared setters unchanged: `prompt()`, `schema()`, `forModel()` + `only()` / `except()` /
`columnHints()` / `columnEnums()`, `sanitize()` / `sanitizeField()`, `provider()`, `timeout()`,
`options()`, `attachments()` (run-level), `tools()`, `conversational()`, `eventSource()`,
`forLivewire()`, `forUser()`, and the internal seams `responseGenerator()` /
`singleResponseGenerator()`.

### Validation (all `InvalidArgumentException`, thrown at `runInline()` / `runQueued()` before any AI call, unless noted)

1. `resultsTo()` called twice → thrown **at the second call**: `'AiGenerator: a run has one
   results destination; ->resultsTo() was already called.'` (For follow-up work on written
   records, spec 51 adds `Create::records()->afterWritten()`.)
2. `inputRows()` called twice → thrown at the second call (same wording pattern).
3. `inputRows()` without `resultsTo()` → `'AiGenerator: ->inputRows() needs ->resultsTo(); rows
   have nowhere to go.'` (Spec 52 adds handlers as a destination; until then only
   `Create` / `Update` exist.)
4. `resultsTo(Create|Update)` without `forModel()` → as today's message.
5. `Update::records()` with `Rows::generate()` or without `inputRows()` → as today's "update needs a
   source" message.
6. `Create::records()` without `inputRows()` → equivalent to `Rows::generate(1)`: one record from
   scratch, as `createRecords()` without `count()` does today (`recordCount` defaults to 1).
7. `forModel()` and `->schema()` both set → throws on **every** mode now, not only the single
   call. This resolves the batch-path ambiguity spec 49 left for §4.6 (the batch path silently
   ignored `->schema()`). *(My call: the reason it was deferred was to do it here.)*
8. `conversational()` with `inputRows()` or a `Create` / `Update` destination → spec 48's guard,
   message updated to the new method names.
9. `runQueued()` without a `Create` / `Update` destination → today's "requires a write terminal"
   message, reworded to `->resultsTo(Create::records() | Update::records())`. Closure sanitizer +
   queued → unchanged guard.
10. `runInline(Inline …)` on a single call (no `resultsTo()`) → `'AiGenerator: run options
    (Inline) only apply to a run with ->resultsTo(); this is a single call.'` Passing no options,
    or `null`, is the single-call form. *(My call: the object is batch-only, so passing it is a
    mistake even when it only switches things off.)*

**Precedence when several rules are violated** (first match wins, tests assert in this order):
rules 1–2 at the setter call; then at the run: 8 (conversational), 7 (both schemas), 3 (rows
without destination), 4 (destination without `forModel()`), 5 (update without source rows),
10 (inline options on a single call), 9 (queued without a write destination).

### `AiGenerateAction` — unchanged public API, new internals

The action keeps its flat API (`->sourceRecords()`, `->count()`, `->batchSize()`,
`->promptContextColumns()`, `->createRecords()`, `->updateRecords()`, `->queued()`, `->tracked()`,
completion handlers, failure report, `->handleUsing()`). Its generator builders translate:

- `makeFromScratchGenerator()` → `->inputRows(Rows::generate($count)…)` +
  `->resultsTo(Create::records())` + `runInline(Inline …)` / `runQueued(Queued …)`;
- `makeBatchGenerator()` → `->inputRows(Rows::from($source)->perCall($size)->context($cols))` +
  `->resultsTo(Create|Update)` + the run options object;
- the `handleUsing()` single call stays a single call (no `inputRows` / `resultsTo`) until spec 52.

**Later specs extend the action, not only the generator.** Spec 50 leaves the action's API
unchanged, but every capability 51–53 add to the generator needs an action counterpart, or it is
headless-only. Spec 52 in particular adds `->onePerCall()`, `->rowAttachments(Closure $perRow)`
and a per-row `->handleUsing()` (receiving `RowResult`); spec 53 adds `->tries()` and the queue
options. A closure source stays an **action** feature: `AiGenerateAction::sourceRecords()` already
evaluates a closure with `$userInput` (e.g. files uploaded in the user-input modal) and passes the
resolved collection to `Rows::from()`, which stays `iterable|Builder` — headless callers already
hold their data and have no Filament DI to resolve a closure with.

Reference scenario for spec 52's docs (agreed 2026-11-25): an action whose user-input modal takes
invoice PDFs (`FileUpload::make('invoices')->multiple()->disk('local')->directory(…)`, stored on
a disk so the queued path can serialise them), `->sourceRecords(fn (array $userInput) => …)` one
row per file, `->onePerCall()`, `->rowAttachments(fn (array $row) => [Document::fromStorage(…)])`,
`->handleUsing(CreateProposal::class)` (an invokable receiving `RowResult`), `->queued()`.

The fake seams (`responseGenerator()`, `singleResponseGenerator()`) and the internal
`BatchRunConfig` (the queued job's serialised config) are unchanged; `BatchRunConfig` is now
filled from the objects.

## Testing

- **The proof of behaviour-neutrality is the `AiGenerateAction` suite**: its tests use the
  action's flat API, which does not change, so they must pass **unedited**
  (`AiGenerateActionTest`, `…BatchingTest`, `…TrackingTest`, `…UserInputTest`,
  `BatchCompletionHandlerTest`, `LiveBatchUpdatesTest`, the fixtures).
- Tests that call `AiGenerator`'s removed setters (`AiGeneratorBatchTest`,
  `Generation/AiGeneratorQueuedTest`, `Generation/AiGeneratorConversationalTest`,
  `Generation/AiGeneratorSingleCallModelTest`) are migrated **mechanically** to the new API with
  their assertions unchanged — except a test that sets both `forModel()` and `->schema()` on a
  batch run, which now asserts rule 7's exception (name it in the report).
  `Generation/AiGeneratorBatchOnlyGuardTest` is deleted (the guard
  is gone); its intent moves to type-level impossibility plus the validation tests below.
- New tests: each validation rule 1–9; each object's setters reach the run (per-call size,
  context columns, track, completion handlers, failure report off); `Rows::from()` accepts every
  source type `sourceRecords()` accepted; `GeneratedRows` has no `perCall()` / `context()`; `Rows::generate(0)` throws; the both-schemas throw on a batch run.

## Docs

- `documentation/ai-generator.md`: a full section for batch + queued runs on the new API. This
  also delivers the **deferred "headless docs for the batch + queued surface"** (`status.md`
  Track A), which had been waiting for a stable API.
- CHANGELOG *Unreleased*: a "Breaking — `AiGenerator`" block with the migration table above.
- `documentation/architecture.md`: the generator class diagram.
- `specs/status.md`: roadmap step 1 progress; strike the deferred headless docs row.

## Non-goals

- Anything marked 51–53 in the target table.
- Any change to `AiGenerateAction`'s public API, to `BatchProcessor`, `RecordWriter`,
  `ProcessChunkJob`, events, or the persistence model.
- Deprecation shims for the removed setters (breaking change accepted; two consumers patched by
  hand).

## Left to the builder

1. Exact wording of the reworded existing messages (rules 4, 5, 8, 9) — keep their meaning.
2. Whether the run-option objects share a small internal base (`track`, `onCompletion`,
   `failureReport` overlap) — fine if it stays internal.
