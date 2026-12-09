# 63 — Editing staged rows by hand (spec 39, slice 3)

> **Status:** Implemented (2026-12-09), branch `feature/edit-staged-rows`, not merged.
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
into its own `edits` column (json), next to the sent comments in `comments`: the editor's id and
display name, the time, and `changes` (field => [old, new]); the row modal shows both in time order.
A new package migration adds the columns (each skipped when present), like
`add_metadata_to_solaris_staged_records_table`. (First implemented with the edits inside `comments`
and a `kind` key; changed the same day, see the implementation notes.)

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

---

## Deviations / implementation notes

- **Where the schema and the sanitizers come from.** The review component never holds the
  generator (spec 59), and the overlay's action cannot hand it one synchronously. So both on the
  review page and in the overlay the component reads them from the run's encrypted stored config,
  like `stagedFieldMetadata()` (spec 61): the new static `AiGenerator::stagedRowEditor($run)` builds
  an internal `Support\Batch\StagedRowEditor` from the stored `->schema()` properties (a `Handle`
  run) or the `->forModel()` columns through `ModelSchemaResolver` (so backed-enum casts are enums),
  plus the stored class sanitizers. The stored config is the action's config at staging time, so
  "the action's config in the overlay" holds. A run whose config could not be stored (or holds no
  schema) offers no editing.
- **Closure sanitizers are not in the stored config.** With a `reviewUsing()` configurator they are
  restored on save via `fromStagedRun()` (its restore check guarantees they are back). Without one
  (possible for an inline-staged overlay run) the edit fields are shown read-only and there is no
  Save changes: storing a value unsanitized would reopen the stored-XSS gap spec 40 closed.
- **Long text vs text.** JSON schema has no "long text", so a string is a textarea when its schema
  `maxLength` is over 255, or its current value is over 80 characters or has a line break;
  otherwise a text input. A failed row's empty long field is therefore a text input.
- **Validation.** Required (from the schema's `required`; `->forModel()` non-nullable columns),
  numeric / integer, enum `in` (Filament's select), plus the schema's `minLength` / `maxLength` /
  `minimum` / `maximum` when present. Required is enforced only on **Save changes** (Add comment
  never trips on the edit fields), and not on a row with a failure reason: decision 4 lets a partial
  fix of a failed row be saved, so its required fields are marked but not enforced.
- **Booleans.** A toggle cannot show "no value": off over a missing value is not a change by itself;
  when a failed row is made Ready, a required boolean left off is stored as `false` with the fix.
- **Changes.** Values are cast to the schema type (numbers compare by value, so `3` vs `3.0` is no
  change), sanitized, and compared again: a value the sanitizer turns back into the stored one is no
  change. Blank inputs store `null`.
- **History entry** (in `edits`): `{user_id, user_name, edited_at, changes: {field: [old, new]}}`,
  plus `fixed: true` and the old `reason` when the save made a failed row complete. The display name
  is the user's Filament name (`HasName`), else `name`, else `email`, else the id. An excluded row
  that failed is fixed the same way (reason cleared, it stays Excluded; Include then makes it Ready).
- **Commented tab.** First built with the edits inside `comments`, which needed driver-specific SQL
  to tell comments from edits. Changed 2026-12-09 (Sten): edits have their own `edits` column, so
  `whereCommented()` is again plain Eloquent (`whereJsonLength('comments', '>', 0)` or a draft) and
  `SolarisStagedRecord::history()` merges both for the modal.
- **Refine.** `_edited` is added to a record only when it has hand edits, and the keep instruction
  (and `_edited` in the leave-out list) only when a sent record has any, so other prompts are
  unchanged. The merge drops the AI's values and metadata for edited fields; a hand-edited required
  field counts as present.
- **Save** submits the row modal's form through a footer action
  (`makeModalSubmitAction('saveRow', ['save' => true])`) and halts, keeping the modal open; the
  fields are refilled with the stored (sanitized) values. Unsaved edits are not kept when moving to
  Previous / Next (only a typed comment is, as before).
- **Row modal layout.** The read-only Proposed section (with metadata keys) stays; the edit fields
  are a "Values" section of the modal's form above the comment box. The history heading is now
  "History" (comments and edits).
- `SolarisStagedRecord::updateWhileStaged()` is public now (the editor stores through it, so a save
  never lands on a run approved or discarded meanwhile).
- **2026-12-09 follow-up: edit mode behind "Edit AI results"; History hidden when empty.** After
  Sten's browser check the row modal opens read-only (Source, Proposed with metadata / Edited
  badges, comment box, History) with no inputs. A footer button **Edit AI results** (only when the
  run is Staged and its sanitizers can run here) switches to edit mode: the Proposed part is replaced
  in place by the inputs, with **Save changes** and **Cancel**; the button hides while editing. Save
  stores as before and returns to read-only; Cancel drops unsaved input; Previous / Next (and
  exclude / include moving on) always open read-only; failed rows also open read-only. Edit mode is a
  `#[Locked]` `editingRowKey` on the component, reset whenever the row action mounts; the modal is
  now built from the row view's parts as schema `View` components (so the inputs can sit where the
  Proposed values were), and switching mode rebuilds the cached modal schema. A save submitted
  outside edit mode stores nothing. The History section (heading included) is hidden when the row has
  no entries; the `no_history` and `row.edit` translations are gone, `actions.edit_results` and
  `actions.cancel_edit` added.
- **Second follow-up (2026-12-09): edit / save / cancel inside the Proposed section; footer Cancel
  removed.** Source and Proposed are compact schema `Section`s. A small gray **Edit** button (pencil)
  is the Proposed section's header action (same visibility rules; absent while editing); in edit mode
  **Save changes** (primary, still a modal submit with the save argument, so Add comment never
  validates the edit fields) and **Cancel edit** (gray) are the section's footer actions, right under
  the inputs. The section's key is `values` (`ReviewStagedRun::PROPOSED_SECTION`), the same as its
  state path in edit mode, so the fields keep their `values.<field>` keys. The row modal has no
  footer Cancel (`->modalCancelAction(false)`); the header ✕ stays. Footer: Add comment and Exclude /
  Include on the left, Previous / Next on the right (an inline `margin-inline-start: auto` on
  Previous). The "Edit AI results" key became `review.actions.edit` ("Edit").

