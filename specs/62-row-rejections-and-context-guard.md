# 62 — Readable row rejections and the context-column guard

> **Status:** Implemented (2026-12-09), branch `feature/row-rejections`, not merged.
> See [Deviations / implementation notes](#deviations--implementation-notes).
>
> **Date:** 2026-12-09.
> **Context:** Two gaps found while browser-testing the reviews in `../filament4-tester`
> ([missing-features](missing-features.md) #18 and #19).

---

## Why

1. **A handler can't reject a row in words a reviewer may read.** Every exception thrown while a
   row is written becomes `handler error: <message>` / `write error: <message>`, flagged
   `is_error` — so colleagues see "An error occurred while processing this row." — retried, and
   `report()`ed. A deliberate rejection ("A user with email … already exists.") is not an error.
2. **Rows that none of the prompt context columns match are still sent to the AI** with only their
   `_index`: a wasted call and a vague AI reason ("only an _index was given").

## Decisions (Sten, 2026-12-09)

1. A contract `Contracts\RejectsRow` (extends `Throwable`) marks an exception as a deliberate
   rejection; `Exceptions\RowRejected` is a ready one: `RowRejected::because(string $reason)`.
2. A `RejectsRow` thrown while writing a row fails it with the message **as written** (no prefix),
   **not** `is_error`, **never retried**, **not** `report()`ed.
3. Where: a `Handle` handler (per row; `Handle::bulk()` rejects the whole chunk with that reason) and
   `Create` / `Update` writes (e.g. a model observer). Inline, queued and on review approve alike.
4. Not in `afterWritten` / `afterChunkWritten` hooks: the row is written already, it stays a hook error.
5. With `->promptContextColumns([...])`, a row that has **none** of them fails **before** the AI
   call: `none of the prompt context columns (a, b) are in this row`, not `is_error`. A row with at
   least one is sent as today. A chunk whose rows all fail this way makes no AI call. Batched,
   one-per-row, queued and staged runs; not from scratch (no input rows).
6. No separate per-run warning: the failed rows carry the reason into the review, the problems table
   and the failure report.

## Testing

Rejection: per-row and bulk handlers, a Create/Update write (model event), queued, review approve;
reason as written, `is_error` false, no retry (tries counted), no `report()`. A plain exception keeps
today's behaviour. Hooks: a `RejectsRow` from `afterWritten` is still a hook error.
Guard: no-match row fails without an AI call (fake asserts not called / call count), partial match is
sent, mixed chunk sends only the matching rows, queued + staged, from scratch unaffected, no guard
without context columns.

## Docs

`ai-generator.md` (handlers and write failures: rejecting a row; prompt context columns: the guard),
`ai-generate-action.md` (short pointers), CHANGELOG, `missing-features.md` #18 / #19 marked done.

## Deviations / implementation notes

No deviation from decisions 1–6. Choices made while implementing:

### Rejection (decisions 1–4)

- `RejectsRow` does **not** extend `NotRetryable`: `NotRetryable` still means an error (prefixed,
  `is_error`, reported). `RetryPolicy::forHandlers()` vetoes both, before `retryWhen`.
- One place turns a write throw into a failure: `BatchProcessor::writeFailure()`, for `writeRow()`
  and `commitChunk()` (so `Handle::bulk()` rejects every row of its chunk). Every path writes
  through it — inline, the queued worker, the inline approve (`writeReconciled()`) and the queued
  approve (`CommitStagedChunkJob` → `commitStagedSlice()`). `afterRow()` / `afterChunk()` hooks
  are untouched, so a `RejectsRow` there stays `row hook error:` / `chunk hook error:` (reported).
- `HandlerTerminal::call()` skips `report()` for a `RejectsRow` (as for `JobInterruptedException`).
- `RowRejected` is `final` with a `because()` factory only; the message is the reason, verbatim.

### Context-column guard (decisions 5–6)

- `BatchPromptBuilder::missingContextReason(array|Model $row): ?string` — null without context
  columns or when `contextForRow()` (auto-exclusions, then the whitelist) is non-empty. A column
  present with a `null` value counts as present.
- `BatchProcessor` takes an optional `precheck` closure (`(row, position): ?string`). `process()`
  fails the rows it rejects (identifier and run-wide position as they would have been) and sends
  the rest **keeping their chunk positions as keys**, so `_index` values and run-wide indexes do
  not shift; a chunk left empty makes no call. `processEach()` checks before the row's prompt,
  files and call. The skipped rows' failures come first in the chunk's outcome.
- `BatchPromptBuilder::enrich()` (update branch) and the closure `$rows` now `array_values()` the
  batch, so a chunk with gaps still renders a JSON list.
- Inline (`runInline`, `stageInline`): `AiGenerator::contextGuard()` is passed as the precheck
  (`InlineRunner::run()` / `runEach()` gained an optional `precheck`).
- Queued batched (`runQueued`, `stageQueued`): decided at **dispatch**, since an update job's
  descriptors carry only the key. `QueuedRunner::dispatch()` (new optional `precheck`) renders the
  chunk's prompt without the skipped rows and hands them to the job as
  `ProcessChunkJob::$skippedRows` (position => reason, a plain property with a default so jobs
  queued before still unserialise); the worker fails them through the same precheck. A chunk whose
  rows are all skipped still gets a job (empty prompt, no AI call); it still passes the throttle
  middleware. The worker's usage-event rows are the sent descriptors only.
- Queued one call per row: a skipped row gets no prompt and **no job** — it is recorded failed at
  dispatch, like a row whose files fail (`QueuedRunner::dispatchEach()` reads an optional 4th tuple
  element, the skip reason); its row files are never resolved. With no row left the run is
  finalised at once (existing behaviour), staged runs included.
- A staged run whose rows all fail the guard is `Staged` (the rows are not errors), not `Failed`.
- Refine is not guarded: a guard-failed staged row a reviewer comments on is sent with its reason
  and comment (and no `_input`, which is empty), as any failed row.
- CHANGELOG: rejection under **Added**, the guard under **Changed** (a behaviour change of
  existing runs, not a bug fix).

