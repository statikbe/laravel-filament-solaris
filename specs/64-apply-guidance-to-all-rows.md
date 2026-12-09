# 64 — Apply guidance to all rows of the review (spec 39, slice 4)

> **Status:** Implemented (2026-12-09), branch `feature/guidance-rerun`, not merged.
>
> **Date:** 2026-12-09.
> **Context:** "Re-run all with this guidance", a slice of [39](39-conversational-preview-exploration.md)
> after [59](59-review-generated-rows.md), [60](60-review-page-and-queued-staging.md) and
> [63](63-edit-staged-rows.md). The "one row at a time" slice is largely covered by the row modal's
> Previous / Next, the tabs and editing (specs 61–63); what is left of it is polish.

---

## Why

Submit review sends only rows with a comment. A reviewer who spots a pattern ("always write names
as First Last", "leave department out of the name") has to comment on every row. One message for
all rows of a tab is the missing step.

## Decisions (Sten, 2026-12-09)

1. **Which rows:** every non-excluded row **on the current tab** (All, Ready, Failed, Needs
   attention, Commented…). Selected rows are already reachable with the bulk comment action.
2. **How:** a normal refine turn in which the general message is each row's comment; a row that
   also has a draft comment sends both (its draft, then the message).
3. **Hand-edited fields stay locked** (spec 63).
4. **Button** next to Submit review: a secondary **Apply to all rows** naming the scope ("Apply to
   6 rows on Failed"), enabled only when the message field is filled and the tab has non-excluded
   rows.
5. **Confirmation** before sending: "This sends N rows to the AI in M calls" (M from the run's rows
   per call).
6. **Inline**, like every refine turn today; refining on the queue is out of scope.
7. **History:** each row sent gets the usual comment entry with the message, marked as sent to all
   rows (e.g. `scope: all`), shown as such in the row modal.

## Behaviour

- The rows are exactly those the reviewer sees: the current tab **and** the search, minus excluded
  rows. The button label counts them.
- The turn goes through the same host relay and `AiGenerator::refine()` path as Submit review, with
  the row set and the message; the general message is not sent a second time as `_message` on top.
- Outcome per row as in refine: revised rows become ready, AI `failed` rows get its reason, unanswered
  rows are unchanged; drafts of the sent rows move to their history; the message field is cleared on
  success and kept when the call fails.
- Nothing to send (empty message, no rows) → the button is disabled; a run no longer Staged refuses
  like every review operation.

## Testing

Scope per tab and search; excluded rows left out; draft + message combined; hand-edited fields kept;
confirmation text (rows, calls); history entry marked `scope: all`; message cleared on success,
kept on failure; disabled states; overlay and review page; a closed run refused.

## Docs

`ai-generate-action.md` (review: applying guidance to all rows), CHANGELOG, `status.md`.

## Deviations / implementation notes

- **Relay:** a new `ReviewOperation::RefineAll` (`refine_all`). `ReviewStagedRun::REQUESTED` carries a
  `rows` param (the row keys, `null` for the other operations); the overlay relays it as
  `reviewRows`, `HostsStagedReview` as `$rows`; `ReviewOperation::handle()` / `perform()` pass it on.
  The host never filters the ids itself: `AiGenerator::refineAll($run, $rowIds, $message, $options)`
  keeps only integer ids of the run's non-excluded rows (`refine()` and `refineAll()` share one
  `refineRows()` path). A blank message or no row left → `StagedRunException::nothingToApply()`
  ("Write a message to the AI, and show the rows to apply it to.").
- **Rows:** the component takes the table's filtered query (tab + search) minus excluded rows,
  across pages, in table order — the same rows the button counts and the confirmation names,
  recomputed on submit.
- **History entry:** one entry per sent row with `scope: all`; its `text` is the comment exactly as
  sent — the message, or the draft, a blank line and the message. The row modal shows a
  "Sent to all rows" badge on it.
- **Calls count:** `AiGenerator::stagedRefineCalls($run, $rows)` from the stored config's rows mode
  and rows per call (from scratch 1, one per row N, batched ⌈N / perCall⌉). When the config cannot
  be read the confirmation names the rows only.
- **Disabled while empty:** the message field is now `->live(debounce: 500)`, so the button
  follows the typing (a server round-trip per pause); the action also refuses server-side.
- **Success notification:** "The AI revised the rows." (`review.notifications.refined_all`); a failure
  uses `review.notifications.refine_all_failed`.
- The message field's placeholder now mentions both uses.

