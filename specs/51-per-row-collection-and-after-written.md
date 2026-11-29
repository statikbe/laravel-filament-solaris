# 51 — Per-row collection + `afterWritten()` / `afterChunkWritten()`

> **Status:** Implemented (2026-11-29).
>
> **Deviations from the design:**
> - A tracked inline from-scratch run now persists its counts and problem rows (it did not before). The from-scratch inline loop moved into `InlineRunner::runFromScratch()`.
> - `InlineRunner::finalize()` takes the hook-error list (not a count), so the failure manifest log can include the details.
> - The worker builds its `RecordWriter` before the AI call, so a job missing its model class or write terminal fails as a whole (unreachable via `runQueued()`).
> - Hook-error reasons are `row hook error: <message>` / `chunk hook error: <message>` (the spec's `afterWritten hook error: ...` was an example).
>
> **Date:** 2026-11-28.
> **Context:** Second implementation spec of roadmap step 1 in [`status.md`](status.md)
> ("terminal + config redesign"), after [50](50-generator-run-api.md). Builds the per-row
> collection step in `BatchProcessor` that [41](41-handler-terminal-and-agent-reuse.md) §7 and
> [42](42-field-metadata-and-selection.md) §8 agreed to build **once**, and spec 42 §5's write-back
> hook on top of it. Next: 52 (`Handle` destinations + one call per row), which reuses the same
> collection step.

---

## Why

Declarative write-back (`Create::records()` / `Update::records()`) writes models and throws their
identity away: `RecordWriter::write()` returns `void`, and `BatchProcessor` only increments
`$succeeded`. An app using write-back can never act on what was written — e.g. Pacioli writing
its `proposal_field_decisions` rows next to the proposal it just created. Spec 52's handler
terminal needs the same thing (capture what each row produced), so the capture is built once, in
the shared core, and lands on the inline and queued paths at the same time.

## Decisions (Sten, 2026-11-28)

1. **Approach B: a `RowTerminal` interface**, not a third loose closure on `BatchProcessor`.
   `RecordWriter` is its first implementation; spec 52's `Handle::using()` / `Handle::bulk()` are
   the next ones. Chosen because 52 is decided and next, so the second implementation is not
   hypothetical.
2. **Two explicit hooks, both built now:** `->afterWritten()` (per row) and
   `->afterChunkWritten()` (per AI call). No single method that switches grain on the closure's
   type hint or parameter name — same reasoning as `Handle::using()` / `Handle::bulk()`.
3. **A throwing hook does not undo or uncount the write** (option 1): the row stays counted as
   succeeded, the error is recorded as a new problem type `hook_error`, processing continues.
4. **`WrittenRecord::$metadata` stays**, always `[]` on the generate side until batch field
   metadata exists. Keeping it fixes the shape now: `array<string, mixed>` keyed by field name,
   the same as the form-side unwrap output.
5. **Hooks take `class-string|Closure`.** Closures work inline; `runQueued()` rejects them (as it
   rejects closure sanitizers). A class-string is resolved from the container on the worker —
   same as `onCompletion()` handlers and the decided `Handle::using(class-string|Closure)`. A
   class must implement a small interface, validated at the setter. Accepting configured
   instances can be added later without breaking anything.

## API

```php
AiGenerator::make()
    ->prompt('Propose a booking for each invoice line.')
    ->forModel(Proposal::class)
    ->inputRows(Rows::from($lines)->perCall(10))
    ->resultsTo(Create::records()
        ->afterWritten(RecordFieldDecisions::class)                 // once per written row
        ->afterChunkWritten(fn (array $written) => Cache::forget('proposals')))  // once per AI call
    ->runInline();
```

| On | Method | Receives |
|---|---|---|
| `Create`, `Update` | `->afterWritten(class-string<AfterWritten>\|Closure(WrittenRecord): void)` | one `WrittenRecord` |
| `Create`, `Update` | `->afterChunkWritten(class-string<AfterChunkWritten>\|Closure(array<int, WrittenRecord>): void)` | the chunk's written rows |
| `AiGenerateAction` | `->afterWritten(...)`, `->afterChunkWritten(...)` — same signatures | same |

```php
namespace Statikbe\FilamentSolaris\Generation\Contracts;   // builder may pick the namespace

interface AfterWritten
{
    public function handle(WrittenRecord $record): void;
}

interface AfterChunkWritten
{
    /** @param  array<int, WrittenRecord>  $records */
    public function handle(array $records): void;
}
```

```php
final readonly class WrittenRecord
{
    /** @param  array<string, mixed>  $metadata  always [] on the generate side for now */
    public function __construct(
        public mixed $identifier,
        public Model $model,
        public mixed $input = null,
        public array $metadata = [],
    ) {}
}
```

Lives next to `FailedRecord` in `Support\Batch\` (the DTO namespace spec 42 §5 names).

- `identifier` / `input` mean exactly what `FailedRecord` documents: PK for update, `_index` for
  create with source rows, `$record[$identifierKey] ?? $index` for from-scratch create. `input` is
  the source row — a live `Model` inline, the plain-array descriptor on the queued worker (that is
  how the worker receives rows today; document it). For from-scratch create there is no source
  row: `input` is `null`. *(My call.)*
- `model` is the model after the write: the created model, or the updated one (inline: the same
  instance; worker: the re-fetched instance).
- **Never serialised.** Built where the write happens, consumed in the same tick. It must not go
  into a job payload, an event, or the problems table.

### Semantics

- **Order:** per row, `writeRow()` → `afterWritten` (if set). After the chunk's rows,
  `afterChunkWritten` (if set) once, with the rows whose write succeeded — rows whose write
  failed are not in it. If no row in the chunk was written, `afterChunkWritten` is not called.
  *(My call: an empty call carries nothing to act on.)*
- **Where:** in-request for `runInline()`, on the worker for `runQueued()` (per job = per chunk,
  as today).
- **No transaction** around a write and its hook (follows from decision 3).
- **A row whose `afterWritten` threw is still passed to `afterChunkWritten`** — it was written.
- **What counts as a chunk:** one AI call's rows. For a from-scratch create, the whole response
  is one chunk.
- **Hook error:** caught as `\Throwable`, `report()`-ed (it is a bug in app code, unlike AI
  failures, which only go to the failure-log channel), and recorded as a `hook_error` problem.
  A per-row error is recorded against that row's identifier; a chunk error is recorded once per
  row passed to `afterChunkWritten` (the written rows only — rows that failed to write or got no
  response already have a `failure` row). *(My call, from the builder check.)* The reason names the hook kind and the message, e.g.
  `afterWritten hook error: <message>`. *(Wording: builder's call.)*

### Validation

Rules 1–2 throw `InvalidArgumentException`; rules 3–4 throw `RuntimeException` (see each).

1. A class-string that does not exist or does not implement the matching interface → thrown at
   the setter.
2. Setting the same hook twice → thrown at the second call (one hook of each kind per
   destination; same pattern as spec 50 rules 1–2).
3. `runQueued()` with a closure hook → thrown before any dispatch:
   `'AiGenerator ->runQueued() cannot serialise a closure afterWritten hook to the worker — use a class implementing AfterWritten, or run inline.'`
   (and the `afterChunkWritten` equivalent). Sits beside the existing closure-sanitizer guard in
   `runQueued()` — outside `validateRun()`, after it — and throws `RuntimeException` like that
   guard. When both a closure sanitizer and a closure hook are set, the sanitizer guard wins
   (it runs first). *(My call, from the builder check: same kind of error, same place, same type.)*
4. On `AiGenerateAction`, `->afterWritten()` / `->afterChunkWritten()` without `->createRecords()`
   / `->updateRecords()` → `RuntimeException` at execution, like the action's existing terminal
   validation.

## Internals

### `RowTerminal`

```php
interface RowTerminal   // internal (@internal), Support\Batch\
{
    /** Write/handle one row; the return value is what gets collected (a Model for write-back). */
    public function writeRow(mixed $identifier, array|Model|null $input, array $attrs): mixed;

    /** Called once per chunk with what writeRow() returned, keyed per row. */
    public function afterChunk(array $rows): void;
}
```

Exact signatures are the builder's — the constraints are: `writeRow` returns what was produced
and may throw (→ the existing "write error" failure); hook errors are reported back to the
processor (not thrown) so it can put them in the outcome. One way: the processor wraps the hook
calls itself and the terminal only exposes the hooks; another: `afterChunk()` returns a list of
hook errors. Either is fine if it stays internal.

- `RecordWriter` implements it: `writeRow()` = today's `write()` returning the model;
  `afterWritten` runs inside the per-row step, `afterChunkWritten` inside `afterChunk()`.
- `BatchProcessor` takes a `RowTerminal` instead of the `$persistRecord` closure, collects
  per-row results for the chunk, and calls `afterChunk()` once after reconciling.
- **The two from-scratch create loops go through the same terminal:** `AiGenerator::runFromScratch()`
  (inline) and `ProcessChunkJob::processFromScratch()` (queued) currently bypass `BatchProcessor`
  with their own write loop. Both must fire the hooks. Routing them through `BatchProcessor` or
  through a shared helper that uses the `RowTerminal` is the builder's call — the requirement is
  one write-and-collect path, not three.

### Outcome, persistence, summary

- `BatchOutcome` gains `array<int, HookError> $hookErrors = []` (new readonly DTO: `identifier`,
  `reason`, `input`, mirroring `FailedRecord`; serialisable, no live model). Default keeps the
  existing constructor calls valid.
- `InMemoryBatchSink` collects them; `DatabaseBatchSink` inserts them as problem rows with
  `type = 'hook_error'` (`input` encoded as today: a model is reduced to its key). **No
  migration** — `solaris_batch_problems.type` already exists. They do **not** increment
  `succeeded`/`failed`/`discarded` on the run row.
- `BatchSummary` gains `int $hookErrors = 0` (appended, defaulted — non-breaking). Inline: from
  the collector. Queued: `FinalizeRun` counts `solaris_batch_problems` rows of type `hook_error`
  for the run. *(My call: derived, so no counter column and no migration.)* `total()` is
  unchanged (hook-error rows are already in `succeeded`).
- The failure report (`BatchFailureReport`) already writes a `type` column, so `hook_error` rows
  appear in it with no change; the inline failure manifest log includes them.
- **Hook errors are discoverable in the UI** (Sten, 2026-11-28, option b): `NotifyOnBatchCompletion::shouldAttachReport()`
  also offers the failure report when `$summary->hookErrors > 0`. The notification itself stays
  as it is (green when nothing failed) — no third outcome state (spec 41 §4.4); a custom message
  is spec 53's `->completionMessage()`.
- `SolarisBatchProgressed` / `SolarisBatchCompleted` payloads are unchanged. *(My call: the
  summary carries the count; changing event signatures is not needed for this.)*

### Queued path

- `BatchRunConfig` gains `?string $afterWritten = null` and `?string $afterChunkWritten = null`
  (class-strings). `ProcessChunkJob` resolves them with `app()` and builds the `RecordWriter`
  with them.
- Guard 3 above runs in `runQueued()` before the existing dispatch.

### `AiGenerateAction`

`->afterWritten()` / `->afterChunkWritten()` store the value and the action's generator builders
pass it onto the `Create::records()` / `Update::records()` they already build. No evaluation of
the closure through Filament DI — the hook signature is fixed (`WrittenRecord` / array).
*(My call: DI adds nothing when the only argument is the record.)*

## Testing

- `BatchProcessor` unit tests (plain arrays, fake terminal): per-row collection, `afterChunk`
  called once with only the written rows, not called when nothing was written, write errors
  excluded, hook errors land in `BatchOutcome::$hookErrors` and leave `succeeded` intact.
- Per path — inline batch, inline from-scratch, queued batch, queued from-scratch — for both
  `Create` and `Update`: `afterWritten` receives the right `identifier` / `model` / `input`;
  `afterChunkWritten` receives the chunk; order per-row-then-chunk; a throwing per-row hook
  yields one `hook_error` row and the run still succeeds; a throwing chunk hook yields one per
  written row — include a chunk where some rows failed to write.
- `WrittenRecord::$metadata === []` on every generate-side path.
- Validation 1–4, and the queued closure-hook guard running after the closure-sanitizer guard.
- `BatchSummary::$hookErrors` inline and queued (via `FinalizeRun`); failure report contains
  `hook_error` rows; the run row counters are unchanged by hook errors; a run with only hook
  errors gets the report link on its completion notification.
- The existing suite passes unedited apart from tests that construct `BatchProcessor` with a
  `$persistRecord` closure (migrate mechanically to a terminal; name them in the report).

## Docs

- `documentation/ai-generator.md`: the two hooks on `Create` / `Update`, the `WrittenRecord`
  fields (incl. "`input` is the plain-array descriptor on the queued worker" and "`metadata` is
  always `[]` on the generate side for now"), hook-error behaviour, class-string for queued runs.
- `AiGenerateAction` docs: the action counterparts.
- CHANGELOG *Unreleased*: Added.
- `specs/status.md`: roadmap step 1 progress; spec 42 step 5 done.
- Spec 42 §5: note it is superseded by this spec (per-row `afterWritten` + `afterChunkWritten`,
  instead of the per-chunk-only `afterRecordsWritten`).

## Non-goals

- `Handle` destinations, `RowResult`, one call per row, per-row attachments (spec 52).
- Filling `WrittenRecord::$metadata` from batch field metadata.
- A run-level collection of what was written (`collectResults()`, spec 53).
- Configured hook instances (later, non-breaking).
- Retrying a failed hook.

## Left to the builder

1. Exact `RowTerminal` signatures and how hook errors travel back to the processor (internal).
2. Whether the from-scratch loops route through `BatchProcessor` or a shared helper.
3. Namespace of the two hook interfaces and `HookError`.
4. Hook-error reason wording.
