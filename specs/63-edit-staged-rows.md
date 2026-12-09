# 63 — Editing staged rows by hand (spec 39, slice 3)

> **Status:** Approved (2026-12-09).
>
> **Date:** 2026-12-09.
> **Context:** Next slice of [39](39-conversational-preview-exploration.md), after
> [59](59-review-generated-rows.md), [60](60-review-page-and-queued-staging.md) and
> [61](61-field-metadata-on-generate-side.md). Other open slices: "re-run all with this guidance",
> one-row-at-a-time review, the form side of 39.

---

## Why

A reviewer can only comment on a row (the AI rewrites it) or exclude it. For a name in the wrong
order or a mistyped email, typing the right value is quicker and cheaper than another AI turn — and
a failed row (`tom willems` without an email) can often be fixed by someone who knows the answer.

## Decisions (Sten, 2026-12-09)

1. **Edit in the row modal.** The proposed values become editable fields next to the comment box,
   with a **Save changes** action. Editing in table cells is out of scope.
2. **Inputs from the run's response schema:** string → text input (textarea for long text);
   number/integer → numeric input; boolean → toggle; enum (incl. a `forModel()` backed-enum
   column) → select of the allowed values; arrays and objects → read-only in this slice.
3. **Validate and sanitize on save:** required fields and types from the same schema; the run's
   sanitizers run on the edited values before they are stored (spec 59 §"Sanitize once").
4. **Failed rows can be fixed by hand.** A failed row whose edit supplies every required value
   becomes **Ready**, marked fixed by hand (its reason moves to the history). A failed row edited
   without every required value stays Failed.
5. **Metadata:** an edited field drops its AI metadata and shows an **Edited** badge instead, so a
   fixed row leaves the Needs attention tab.
6. **History:** each save adds an entry to the row's history next to the comments: who, when, and per
   changed field the old and the new value.
7. **Refine keeps hand edits.** Hand-edited fields are locked for later AI turns: the refine prompt
   tells the AI those fields are set by the reviewer, and any change the AI returns for them is
   ignored.
8. **Access:** whoever may review the run (`canReview()`), only while it is Staged; overlay and
   review page alike. Concurrent saves: last write wins.
9. **Out of scope:** adding rows by hand, undoing an edit, editing in table cells, lists/objects.

## Data

`solaris_staged_records` gets `edited_fields` (json, nullable): the fields a reviewer set, so the
badge, the refine lock and the history can tell them apart from AI values. The history entry goes
into the existing `comments` array with a `kind` of `edit` (existing entries are comments), the
editor's id and display name, the time, and `changes` (field => [old, new]). A new package
migration adds the column (no-op when present), like `add_metadata_to_solaris_staged_records_table`.

## Behaviour

- **The form** is built when the modal opens, from the run's schema (rebuilt from the stored config
  on the review page; the action's config in the overlay). Fields the schema doesn't describe are
  shown read-only. Values are prefilled from `proposed` (empty for a failed row).
- **Save** validates, sanitizes, stores the changed fields in `proposed`, adds them to
  `edited_fields`, clears their metadata, appends the history entry, and — for a failed row with
  every required value — sets it Ready and clears the reason. Nothing changed → nothing stored.
  The row's draft comment is untouched. Save keeps the modal open (Previous / Next still work).
- **Refine:** the records block shows each row's hand-edited fields (e.g. `_edited: ["email"]`)
  with an instruction to keep them; the merge skips the AI's values for those fields.
- **Approve** writes `proposed` as stored (already sanitized) — no change.
- **Table:** an edited value shows the **Edited** badge (gray, pencil icon) in place of the
  metadata badge; the row modal history lists edits with their changes.

## Testing

Form fields per schema type (text, long text, number, boolean, enum, backed-enum column, read-only
array); validation errors (required, type, enum); sanitizers applied on save; changed-fields-only
storage and no-op save; failed → Ready with every required value, stays Failed without; metadata
cleared + Edited badge + leaves Needs attention; history entry (who, when, old/new); refine prompt
lists edited fields and the merge keeps them; access (other user, closed run); review page and
overlay; approve writes the edited values.

## Docs

`ai-generate-action.md` (review: editing rows), `configuration.md` (the migration), CHANGELOG,
`status.md`.
