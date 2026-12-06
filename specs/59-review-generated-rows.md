# 59 — Review generated rows before writing (spec 39, slice 1)

> **Status:** Design approved (2026-12-06), not implemented.
>
> **Date:** 2026-12-06.
> **Context:** First slice of [39](39-conversational-preview-exploration.md) (Approach A, stage →
> preview → refine → approve). After [58](58-fakes-on-laravel-ai.md). Next slices: review page +
> queued staging; hand editing; "re-run all with this guidance"; one-row-at-a-time review; the form
> side of 39.

---

## Why

An `AiGenerateAction` run writes as it goes. For imports and enrichment a plausible-but-wrong row
(right VAT format, wrong company) is written before anyone sees it. Users need to review the
generated rows, comment on them, let the AI refine, and only then write.

## Decisions (Sten, 2026-12-04 → 2026-12-06)

1. **Own conversation layer on laravel/ai — not laravel/converse.** Converse streams text turns
   through queued jobs with globally registered bots; it cannot do structured output, same-request
   turns or per-action agents. Stay compatible with a later converse-based "Solaris chat": the
   laravel/ai `conversationId` is the only conversation key, the participant is the signed-in user,
   the engine stays headless (`stage` / `refine` / `commit` / `discard`), no `converse_*` tables.
2. **One review component** (Livewire), shown first as an **overlay** after an inline run —
   full-screen by default, slide-over optional. The same component on a review page comes later.
3. **Row actions:** Comment (draft), Exclude / Include. **Bulk actions:** Comment on selected rows
   (adds the text to each row's draft on a new line), Exclude / Include, Clear draft comment.
4. **Submit review** sends the general message plus every commented row (current values + comment)
   as one turn of the run's conversation.
5. **A refine turn sends only commented rows** (option a), chunked by `batchSize`. A turn with no
   row comments is refused with a hint (comment on or select rows).
6. **Staged rows live in a new table `solaris_staged_records`**, deleted on Approve and on Discard —
   **no audit trail by default**. Abandoned `Staged` runs are pruned by last activity through
   `solaris:prune-batch-runs --staged-days=` / `batch_tracking.database.pruning.staged_after_days`
   (opt-in, like the existing window). `Discarded` runs are pruned like `Completed` / `Failed`.

## API

| Where | Member | Notes |
|---|---|---|
| `AiGenerateAction` | `->withPreview(bool $preview = true)`, `->previewSlideOver(bool $slideOver = true)` | lifts spec 57's rejection of `withPreview()` on this action; `conversational()` stays rejected |
| `AiGenerator` | `->stageInline(): SolarisBatchRun` | runs like `runInline()` but writes nothing; returns the `Staged` run |
| `AiGenerator` | `refine(SolarisBatchRun $run, ?string $message): SolarisBatchRun` | sends the general message + the run's draft row comments as one turn |
| `AiGenerator` | `commit(SolarisBatchRun $run): BatchSummary`, `discard(SolarisBatchRun $run): void` | |
| `SolarisBatchRun` | statuses `Staged`, `Discarded`; `conversation_id`; `stagedRecords(): HasMany` | |
| `SolarisStagedRecord` | `id` (run-wide row id), `batch_run_id` (FK, cascade), `position`, `source` (json), `proposed` (json), `status` (`ready` / `failed` / `excluded`), `reason`, `draft_comment`, `comments` (json history: text, sent at, changed fields), `changed_in_turn` | model + migration `create_solaris_staged_records_table` |
| config | `batch_tracking.database.tables.staged_records`, `batch_tracking.database.pruning.staged_after_days` | |

Draft comments / exclusion are set through small methods on `SolarisStagedRecord` (or the run) so
the headless API and the UI share them (exact names left to the builder).

## Behaviour

- **Staging.** Generation runs exactly as today (inline, chunked, retries, sanitizers, one call per
  row) but rows go to a `StagingWriter` instead of the destination — a swap of the persist step;
  `BatchProcessor` is unchanged. Failed rows are staged too (status `failed`, reason). The run gets a
  laravel/ai conversation (`conversation_id`) for the refine turns. Requires a tracked run.
- **Refine turn.** Continue the run's conversation with: the run's instructions, the general message,
  and a `## Records` block of the commented rows as `{"_row": <id>, …proposed…, "_comment": "…"}`.
  The AI returns `records` / `failed` keyed by `_row`. Staged rows are updated (proposed, status,
  reason); the draft comment moves to the history with the changed fields; `changed_in_turn` marks
  rows changed in this turn. Excluded rows are never sent.
- **Approve (`commit`).** Every `ready`, non-excluded row goes through the run's real destination
  (`Create` / `Update` / `Handle`) **inline**, giving the normal summary, completion notification,
  collected results and failure report; rows still `failed` are reported as failures; excluded rows
  are skipped (not failures). Staged rows are then deleted; the run ends `Completed` (or `Failed` as
  today).
- **Discard.** Run → `Discarded`, staged rows deleted, nothing written.
- **Not in this slice — rejected with a clear message:** `withPreview()` together with `->queued()`;
  `withPreview()` on the single-call path (no records / no `forModel` batch).

## Review UI

- Header: counts (ready / failed / excluded / commented).
- Filament table over the staged rows: columns from the schema fields + status + 💬 draft marker +
  "changed in last turn" marker; filters all / ready / failed / commented / excluded; search;
  pagination; select-all across pages for the bulk actions.
- Row click → modal: source vs proposed values, reason, comment history; row actions there too.
- Chat box (general message) + **Submit review**.
- Footer: **Approve & write N** / **Discard**.

## Testing

Headless and through the action, under the spec 58 fakes: stage / refine / commit / discard; each
destination; excluded and still-failing rows; bulk comment appends to drafts; a turn with no
comments is refused; staged rows deleted on Approve and Discard; pruning of abandoned / discarded
runs; rejected combinations; the review component (Livewire test: filters, row and bulk actions,
submit, approve, discard). `pest`, `pest --parallel`, `composer analyse`, `pint --test` green.

## Docs

"Review before writing" sections in `documentation/ai-generate-action.md` and
`documentation/ai-generator.md`; configuration docs (table, pruning window); CHANGELOG *Unreleased*;
`specs/status.md`; spec 39's open questions updated (staging store = table; continued batch reuses
the same run; guidance = row comments).

## Non-goals

Review page and queued staging; editing rows by hand; "re-run all with this guidance"; reviewing one
row at a time; the form side of spec 39; an audit trail; laravel/converse integration.
