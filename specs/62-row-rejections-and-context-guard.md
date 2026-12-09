# 62 — Readable row rejections and the context-column guard

> **Status:** Approved (2026-12-09).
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
