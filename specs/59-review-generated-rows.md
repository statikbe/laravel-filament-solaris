# 59 — Review generated rows before writing (spec 39, slice 1)

> **Status:** Implemented (2026-12-06, branch `feature/review-rows`, not merged). Design approved
> 2026-12-06. See [Deviations / implementation notes](#deviations--implementation-notes).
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

## Unfinished reviews (Sten, 2026-12-06)

1. **Close confirmation.** The overlay's close button asks first: "This review isn't finished"
   with the counts (ready / failed / unsent draft comments) and three choices — **Keep for later**
   (run stays `Staged`), **Discard review** (same as Discard), **Back to review** (cancel the close).
2. **Resume before a new run.** When the user starts the action and has `Staged` runs from **this
   action on this page** (same user, `action_name`, `page`), a step is shown **before** the action's
   own form (or before staging when it has no form): one line per run (when, row counts) with
   **Resume** (reopen the overlay for that run, bound as usual — run + action + page + user) and
   **Discard**, plus **Start a new run anyway**. No step when there are none.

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

## Deviations / implementation notes

Implemented 2026-12-06 in seven tasks (`4d3a2a7..HEAD` on `feature/review-rows`). Suite 1645 → 1799.

**API changes against the table above**

- `stageInline(?Inline $options = null)`, `refine(SolarisBatchRun $run, ?string $message = null, ?Inline $options = null)` and `commit(SolarisBatchRun $run, ?Inline $options = null)` take the run's `Inline`: refine needs its AI-call retries, commit its completion handlers, failure report and completion message (a closure, so it cannot be stored on the run). Callers pass the same `Inline` to every step; the action does.
- `SolarisStagedRecord` helpers: `addDraftComment()`, `clearDraftComment()`, `hasDraftComment()`, `exclude()`, `include()` (back to `Failed` when the row has a reason, `Ready` otherwise), `isExcluded()`, `sourceIdentity()`. Each row save touches the run (`$touches`), so staged pruning keys on the run's `updated_at`.
- New columns `source_type` / `source_key` on the staged rows (see Security below), and an extra `comments` history shape: `text`, `sent_at`, `turn`, `outcome` (`updated` / `failed` / `no_response`), `changed`, `reason`.
- Run meta: `staging.columns` (schema field names, the table's columns), `staging.source_types`, `staging.turn`, and `staged_total` on commit.
- `StagedRunException` (`notStaged`, `notOwner`, `notReviewable`, `nothingToRefine`), translated in a new `review` lang group (en / nl / fr).
- The prune command is `solaris:prune-batches` (the existing name), not `solaris:prune-batch-runs` as Decision 6 says: `--staged-days=` was added to it.
- `conversation_id` comes in a separate `add_conversation_id_to_solaris_batch_runs_table` migration for upgrades (the runs table shipped in 0.4.x); the create stub also has it for fresh installs, and the add migration is a no-op when the column exists.

**Refine turn**

- Each sent record also carries `_input` (the source row as the prompt showed it; left out from scratch) and `_reason` (failed rows only), besides `_row`, the proposed values and `_comment`. The staging calls are stateless, so the conversation starts at the first refine turn; without the input the AI could not fix "wrong company" or a failed row with no values.
- Returned records are cut to the schema fields. A record that, merged over the row's values, still misses a required field is not applied: the row stays (or becomes) `failed` with `incomplete answer: missing …`.
- A row the AI does not answer is unchanged; its comment still moves to the history (`no_response`), because it was sent and is part of the conversation.
- The AI's `_message` reply is not stored on the run (it is in the laravel/ai conversation when there is a user).
- Per-row attachments and the action's attachments are not resent on refine; run-level `AiGenerator::attachments()` are.

**Ownership**

- `SolarisBatchRun::ensureActingUser()` guards `refine()` / `commit()` / `discard()`: a run staged for a user can only be acted on as that user (`forUser()` or the signed-in user); a run without a user is open to anyone headless. Users are compared by auth identifier only.
- `SolarisBatchRun::ensureReviewer()` guards the UI: it also refuses a run without a user, so guests cannot review. It runs in `ReviewOperation::handle()` against `auth()->user()` **before** the host builds the generator, and on the component's mount and every hydrate (403).

**Security (from the task reviews)**

- Model identity is kept out of row data: `source_type` / `source_key` are set only by the staging writer for a real `Model`; `_model` / `_key` keys in an array row are dropped. Commit re-fetches only types on an allow-list (`meta.staging.source_types` plus the generator's `forModel()` class), and an Update row must be an instance of that class. Otherwise the row fails with `source type not allowed`. Cost: a `Handle` handler over array rows no longer sees their `_model` / `_key` keys at commit (a live run still passes them).
- Host binding. The component dispatches `REQUESTED` to the window, so a host must only act on its own run: `HostsStagedReview` keeps a `#[Locked]` run id set by `openStagedReview()`, and ignores other runs by default. The action binds its overlay with an HMAC (`app.key`) of run id + action name + host Livewire class + user id, carried as a mounted-action argument; the review handler also checks the run's `action_name` and `page` against the action and its page. Without an app key `->withPreview()` throws before staging.
- Approve / discard claim the run with one conditional update (`WHERE status = staged`), so a double click or a second tab cannot write twice; a refine that loses that race is not applied.
- Errors from the review operations show a translated title only; the exception message is added only with `app.debug`.

**The overlay (Task 6)**

- The overlay is a nested Filament action (`AiGenerateAction::REVIEW_ACTION`) mounted on top of the action, rendering the review component. An Alpine relay in the host page's DOM turns `REQUESTED` into `callMountedAction()`; the action rebuilds the generator from its config and the run's stored `meta.userInput` on every request, and answers with `UPDATED`. The event seam (`REQUESTED` / `UPDATED` + `ReviewOperation::handle()`) is what a later review page reuses.
- Review requests do not reload the source: refine and commit build the generator with an empty source (only per-call size, context columns and per-row file resolver are used), and discard builds a bare generator. Staging resolves the source once.
- `->withPreview()` forces a tracked run and stores the user-input form values on it until it is pruned.
- `->previewSlideOver()` uses `Width::SevenExtraLarge` (a full-width slide-over made no sense); the default is a `Width::Screen` modal.

**Rulings taken during the build (with their cost)**

1. **Sanitize once.** Sanitizers run when a row is staged and when it is refined; commit writes `proposed` as stored. Cost: when hand editing lands, edited fields must be sanitized on save.
2. **Ownership = the run's user.** Cost: a colleague cannot refine or approve someone else's review (a later slice could add policies).
3. **`total` on commit** = the committed (non-excluded) rows, so `succeeded + failed = total`; the original count goes to `meta.staged_total`. A commit that throws midway stays `Failed` with its staged rows (no rollback, which could duplicate Creates; no retry path). Refined by [spec 60](60-review-page-and-queued-staging.md): each written chunk's staged rows are deleted as it is written, so a failed approve keeps only the unwritten rows.
4. **UI authorisation in the host seam.** Ownership is checked in `ReviewOperation::handle()` before host code runs, the UI refuses runs without a user, and a host is bound to its locked run id by default. Cost: a host reviewing several runs must override `hostsStagedReview()`.
5. **No source reload on review requests** (see above). Cost: more complexity in the action's generator rebuild.
6. **Closing the overlay.** It cannot be closed by click-away or Escape, only explicitly; closing keeps the run `Staged` as the spec says, and the docs recommend `staged_after_days`. Cost: abandoned runs stay until pruned. Superseded by the "Unfinished reviews" addendum (below): closing asks first, and a kept run can be resumed from the action.

**Unfinished reviews (addendum, implemented 2026-12-06)**

- **Close confirmation.** The overlay has no ✕ (`->modalCloseButton(false)`); a **Close** button in its (sticky) footer is a nested action (`AiGenerateAction::CLOSE_REVIEW_ACTION`). While the run is `Staged` (and the overlay's token and run/action/page binding hold) it opens a confirmation over the overlay with the counts (`SolarisBatchRun::stagedRowCounts()`, now shared with the review component): its submit is **Keep for later** (cancels the whole stack, run stays `Staged`), its cancel is **Back to review** (closes the confirmation only), and **Discard review** is a nested footer action (`DISCARD_ON_CLOSE_ACTION`) that goes through the same path as the overlay's Discard (`performReviewOperation()`: token, binding, `ReviewOperation::handle()`, `UPDATED`). When the run is no longer `Staged`, the close action has no modal and closes everything. The client can still call `unmountAction` directly; that only closes (the run stays `Staged`), so the confirmation is a UX guard, not a security one.
- **Resume step.** A nested action (`RESUME_ACTION`) mounted on top of the action from its `mount()`, before the form is shown, when the signed-in user has `Staged` runs with this `action_name` and `page`. An action without a form would otherwise run as soon as it is mounted: `mount()` sets a `solarisResumeStep` argument on the action and `hasModal()` returns true while it is set, so the action waits under the step. The step lists the newest five (`UNFINISHED_REVIEWS_SHOWN`) with "+N more"; **Resume** (`RESUME_RUN_ACTION`, `runId` argument) and **Discard** (`DISCARD_RUN_ACTION`, with a confirmation) are nested actions of the step. Both look the client-sent id up in the same query (user + action + page + `Staged`), so a crafted id of another user's, action's or page's run, or a run no longer in review, is refused before a token is minted. Resume pops the button and the step and mounts the overlay with a fresh token, exactly like a just-staged run. **Start a new run anyway** is the step's submit: it pops the step, and for an action without a form calls the action straight away. Closing the step closes the action (`cancelParentActionsOnClose`). After a discard from the list the step stays open, with an empty-state line when none are left (it does not start a run by itself).
- **Record binding (review fix).** A record action (per-row table action, record page) binds its review to the mounted record: at staging, `meta.review_record` = `morph class|key` (an array record: `array|sha256(json)`; nothing for an action without a record). The HMAC token includes it, `stagedHere()` (used by every review request, the close confirmation and Discard review) requires it to match the record the action is mounted on now, and the step's list / Resume / Discard are scoped by it (`whereNull` for header actions). A run staged on row A is not listed, resumable or approvable from row B. The owner record of the page is part of the identity too (`getOwnerRecord()` when the Livewire component has it, e.g. a relation manager): `owner:morph|key/record:morph|key`, either part left out when absent, so a header action in a relation manager is bound to its owner.
- Resume re-checks the action as staging would (`validateConfiguration()`, a closure-gated `->queued()` against the run's stored user input), so a reconfigured action cannot reopen an old run. Start a new run anyway drops the `solarisResumeStep` marker before going on. Resuming continues the run's laravel/ai conversation (`conversation_id` on the run; tested).
- Cost: the step query runs on every mount of a `->withPreview()` action (indexed on `user_id, action_name, page`). The `solarisResumeStep` argument is client-settable, but it only keeps the action's modal open.

**Known limits, deferred**

- Not browser-checked: the overlay layout, the slide-over, the nested row modal's stacking, the Alpine relay and the pending state; nor the close confirmation over the overlay and the resume step.
- On commit, chunk boundaries for a bulk handler follow the non-excluded rows, so they shift with exclusions.
- Minor follow-ups noted in the task reviews: `SolarisStagedRecord::$guarded = []` (lock down as defence in depth); a refine turn that fails after some chunks keeps those chunks applied, and its changed markers can be lost when the turn is resubmitted; an approve that claims the run between two refine chunks keeps the earlier chunks; an orphan conversation on a first-turn retry; same-class host instances (a relation manager per owner record, multi-panel) share a token, still owner-only; a same-named header and row action on one page are indistinguishable; refine has no claim against a second tab refining at the same time; uploaded files in the user-input form are stored as their serialised state.
