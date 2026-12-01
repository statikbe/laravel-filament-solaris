# 56 — Collected results and a custom completion message

> **Status:** Implemented (2026-12-02), branch `feature/collected-results`. See "Deviations / implementation notes" at the end.
>
> **Date:** 2026-12-01.
> **Context:** Last implementation spec of roadmap step 1 in [`status.md`](status.md), after
> [55](55-retries.md). Implements [41](41-handler-terminal-and-agent-reuse.md) §4.1 (result
> collection) and §4.4 (`->completionMessage()`), extended to the write destinations. Next:
> release 0.5.

---

## Why

A run's summary carries counts only. For write-back the records are in the table, but nothing
says *which* records a run created or updated; for a handler run (Pacioli's proposals) the ids
the handler produced are gone entirely. A dropzone that finishes with "8 succeeded" cannot link
the user to what it just made. And the completion notification always says "N succeeded", even
when the app knows three of those need attention ([41](41-handler-terminal-and-agent-reuse.md)
§4.4 — no third outcome state; let the app write the text).

## Decisions (Sten, 2026-12-01)

1. **Results are stored in a new table, `solaris_batch_results`** (option a) — complete,
   queryable, deleted with the run, identical inline and queued.
2. **A result can link to a model through a morph relation**, `subject_type` / `subject_id`
   (`$result->subject`) — the created / updated model for write destinations, or a model a handler
   returns.
3. **Collection is opt-in on every destination**: `Create::records()->collectResults()`,
   `Update::records()->collectResults()`, `Handle::using(...)->collectResults()` (spec 41 had it on
   handlers only; the morph link makes it free for writes).
4. **Handler output stays sanitized** (spec 52) — spec 41 §4.5 is marked superseded on that point.

## API

```php
AiGenerator::make()
    // ...
    ->resultsTo(Handle::using(CreateProposal::class)->collectResults())   // or Create/Update::records()->collectResults()
    ->runQueued(Queued::make()->completionMessage(ProposalsReadyMessage::class));

$summary = $generator->runInline(Inline::make()->completionMessage(
    fn (BatchSummary $summary, array $results) => "{$summary->succeeded} proposals, ".
        collect($results)->filter(fn (SolarisBatchResult $r) => $r->value['needs_relation'] ?? false)->count().' need a relation',
));

$summary->results;           // array<int, SolarisBatchResult|CollectedResult>, first N
$summary->resultsTruncated;  // bool
SolarisBatchRun::find($id)->results()->with('subject')->get();
```

| Where | Method | Notes |
|---|---|---|
| `Create`, `Update`, `Handle` | `->collectResults(bool $collect = true): static` | off by default |
| `Inline`, `Queued` | `->completionMessage(class-string<CompletionMessage>\|Closure(BatchSummary, array): ?string $message): static` | Closure inline only; `runQueued()` rejects a Closure (same pattern / message style as the spec 52 closure-handler guard) |
| `Contracts` | `interface CompletionMessage { public function message(BatchSummary $summary, array $results): ?string; }` | |
| `AiGenerateAction` | `->collectResults(bool $collect = true)`, `->completionMessage(class-string\|Closure $message)` | forwarded to the destination / run options it builds; `collectResults` applies to `createRecords()` / `updateRecords()` / per-row & per-chunk handlers; ignored on the single-call path |
| `BatchSummary` | `public array $results = []`, `public bool $resultsTruncated = false` (appended, defaulted) | |
| config | `batch_tracking.results.summary_limit` (default 100) | cap of `$summary->results` |

## Storage

New migration `create_solaris_batch_results_table` (table name configurable like the others:
`batch_tracking.database.tables.results`, default `solaris_batch_results`):

| Column | Type | Notes |
|---|---|---|
| `id` | big increments | |
| `batch_run_id` | foreign uuid → runs table, cascade on delete | pruned with the run (existing prune command) |
| `index` | unsigned integer | the row's run-wide position (`RowResult::$index`; for write runs the run-wide position as well) *(see Left to the builder 1)* |
| `key` | string, nullable | `RowResult::$key` for handler runs; `"{runId}:{index}"` for write runs |
| `value` | json, nullable | the handler's return value when it isn't a model |
| `subject_type` / `subject_id` | string, nullable, indexed together | `subject_id` is a **string** so int, UUID and ULID keys all work; type via `getMorphClass()` (respects the app's morph map) |
| timestamps | | |

Model `Models\SolarisBatchResult` (`subject(): MorphTo`, `run(): BelongsTo`, `value` cast to
array/mixed); `SolarisBatchRun::results(): HasMany`.

## Behaviour

### Collecting
- **Write destinations** (`collectResults()` on `Create` / `Update`): for every **written** row, one
  result with the morph to the written model (`WrittenRecord::$model`) and no value. Rows that
  failed to write produce no result.
- **Handlers**: for every row the handler **accepted** (per row: did not throw after retries; per
  chunk: the chunk call succeeded) one result is stored — one result row per input row, always.
  What it holds (Sten, 2026-12-01, from the builder check):
  - **Per-row handler (`Handle::using`)**: a returned Eloquent `Model` → the result's `subject`
    (morph), `value` empty; anything else → `value` (see "Stored values" below).
  - **Per-chunk handler (`Handle::bulk`)**: if the return value **lines up with the chunk's rows**
    it is spread, one item per row — either a **list with exactly as many items as the chunk has
    rows** (matched by position, in the order the rows were passed) or an **array keyed by
    `RowResult::$index` or `RowResult::$key`** (keys matched per row; a row whose key is missing
    gets an empty result). Each item is then treated like a per-row return (a `Model` → `subject`,
    else `value`). Any other return value (a scalar, a list of the wrong length, …) is stored as
    the first row's `value`, the other rows get empty results — documented.
  - **Stored values**: JSON-encoded. Eloquent models **nested anywhere** inside a value are reduced
    to a reference `['type' => <morph class>, 'id' => <key>]` — never a dump of their attributes.
    A value that still can't be JSON-encoded → the row stays succeeded, `value = null`, and the
    error is `report()`-ed.
- Collection never changes `succeeded` / `failed`; a failure to store a result is `report()`-ed and
  does not fail the row.
- **Where it is stored**: tracked / queued runs → `solaris_batch_results` (through the run's sinks,
  inserted per chunk / per row like problems). Untracked inline runs have no run row → kept in
  memory and returned on the summary only (as `CollectedResult` value objects with the same fields:
  `index`, `key`, `value`, `subject` (the model instance)). *(My call.)*

### The summary
- `BatchSummary::$results` = the first `summary_limit` results ordered by `index` (tracked/queued:
  `SolarisBatchResult` models with `subject` eager-loaded; untracked inline: `CollectedResult`s);
  `$resultsTruncated` = more exist. Empty when collection is off.
- The queued path fills them in `FinalizeRun`; the inline path in `InlineRunner`.

### Completion message
- After the run, before completion handlers run, the summary's message is resolved: the
  `CompletionMessage` (class resolved from the container on the worker / Closure inline) is called
  with the summary and `$summary->results`; a non-empty string becomes `BatchSummary::$message`
  (new appended `?string $message = null`); `null` / `''` → no custom message.
- `NotifyOnBatchCompletion` uses `$summary->message` as the notification **title** when set; the
  colour (success / warning / danger) and the failure-report actions stay as today.
- Queued: the message class-string travels in the run row's `meta` (like completion handlers), so
  `FinalizeRun` can resolve it.
- A message callable that throws → `report()`-ed, default title used.
- The action's `->completionMessage(Closure)` is evaluated with Filament closure injection
  (`$summary`, `$results`, `$userInput`), like the action's other closures. *(My call.)*

### Robustness *(my calls, from the builder check)*
- When collection is off, nothing touches `solaris_batch_results` (no inserts, and `FinalizeRun` /
  `InlineRunner` skip the results query), so an app that hasn't run the new migration keeps working
  until it turns collection on.
- An app with an enforced morph map whose subject model isn't mapped: the store error is
  `report()`-ed and the run continues (no result for that row).

## Testing

- Migration + models: relations (`results`, `subject`, `run`), cascade on run delete, prune removes
  results.
- Collecting, inline and queued (sync): Create / Update store the morph to the written model;
  Handle stores a JSON value, a returned model as the morph, a non-serialisable value as `null` +
  reported; nested models reduced to references; bulk: a list of the chunk's length spread by
  position, an array keyed by index / key spread by key, anything else on the first row; off by
  default stores nothing and never queries the table (works without the migration); failed rows
  store nothing; UUID-keyed subject model works.
- Summary: `results` capped at `summary_limit` with `resultsTruncated`; ordered by index; untracked
  inline returns `CollectedResult`s.
- Completion message: Closure inline and class queued; result used as the notification title (colour
  and report actions unchanged); `null` → default title; throwing callable → reported + default;
  queued Closure rejected.
- Action: `->collectResults()` and `->completionMessage()` reach the run; ignored on the single call.
- Upgrade safety: new `BatchRunConfig` fields defaulted (spec 54 `__unserialize`).
- Existing tests pass unedited.

## Docs

- `documentation/ai-generator.md`: "Collected results" + "Completion message" sections (the table,
  `$result->subject`, morph-map note, summary cap, untracked inline behaviour).
- `documentation/ai-generate-action.md`: action setters + an example notification text.
- Configuration docs: `batch_tracking.results.summary_limit`, `batch_tracking.database.tables.results`.
- Upgrade note: publish / run the new migration.
- CHANGELOG *Unreleased*: Added. `specs/status.md`: roadmap step 1 complete → release 0.5 next.
- `specs/41-handler-terminal-and-agent-reuse.md` §4.5: superseded note (done with this spec).

## Non-goals

- A UI listing a run's results (apps build it from `SolarisBatchRun::results()`).
- Collecting results on single calls / `AiFormAction`.
- A third outcome state (41 §4.4).

## Left to the builder

1. Whether write runs store the run-wide position as `index` (needs the processor's run-wide
   identifier for write terminals in batched mode — it currently keeps chunk-local `_index`); if
   that is invasive, store the written model's key ordering instead and document it.
2. Exact names of the value object and the config keys.

---

## Deviations / implementation notes

Decided during implementation (2026-12-02):

- **Left to the builder 1:** write runs store the run-wide row position as `index`, key `"{runId}:{index}"` (a per-run UUID when untracked). For a from-scratch `Create`, `index` is the position in the AI's response.
- **Bulk spreading order** (`Handle::bulk`): (1) a list with exactly as many items as rows → by position; (2) else if every key is one of the chunk rows' `index` values, or every key is one of the rows' `key` values → by key, a row without an entry gets an empty result; (3) else the whole value on the first row, empty results for the others. Unknown or extra keys → rule 3. A returned `Collection` (any `Enumerable`) is spread like its array; a bare `Arrayable` is not converted (rule 3).
- **Stored values:** nested models → `['type' => morph class, 'id' => key]`; DateTimes as ATOM strings; an empty object as `[]`; values deeper than 64 levels or with more than 10 000 nodes, cyclic, or otherwise non-encodable → `value` null, error `report()`-ed, row stays succeeded.
- **Run `meta`:** `collect_results` and `completionMessage` are written only when set (absent = off).
- **Summary read failure:** if reading the results table fails (e.g. collection on before the migration was run) the error is reported and the run still completes (queued: empty results; tracked inline: in-memory fallback).
- **Completion message:** a `Stringable` is cast to a string; any other non-string return (from a Closure) is treated as no message; a throw is reported and the default title used; a class missing on the worker is reported too. The action setter validates class-strings eagerly (`InvalidArgumentException`). A queued action with a Closure fails at run time with the generator's `RuntimeException`.
- **Surrounding transactions (mitigated):** on Postgres a failed statement aborts a surrounding DB transaction (e.g. sync-queue batches, which run inside `Batch::add`'s transaction), even when caught. The results insert and the summary read each run in their own nested transaction (a SAVEPOINT inside an open one), still caught + `report()`-ed outside it. Result rows are built one by one, so an unencodable row (e.g. an unmapped subject under an enforced morph map) is reported and skipped without losing the rest of the chunk.
- **Off by default:** no migration needed until collection is turned on.
