# 61 — Field metadata on the generate side (AiGenerator, AiGenerateAction, review)

> **Status:** Implemented (2026-12-09), branch `feature/generate-field-metadata`, not merged.
>
> **Date:** 2026-12-09.
> **Context:** Follow-up of [45](45-field-metadata-core.md), [46](46-metadata-presets.md) and
> [47](47-field-annotations.md), which brought per-field metadata to `AiFormAction` and left
> "metadata on `AiGenerator` / `AiGenerateAction`" out of scope. Builds on the review of
> [59](59-review-generated-rows.md) / [60](60-review-page-and-queued-staging.md).

---

## Why

A reviewer of a generated import has to decide row by row whether a value can be trusted. The AI
knows more than it says: whether it copied a value from the source or made it up. In the user
import of the tester, `koen vermeulen at koen dot vermeulen at acme dot be` yields an email the AI
*rebuilt*; `jan.peeters@acme.be` it *copied*. Showing that per field — the evidence and confidence
presets `AiFormAction` already has — lets the reviewer approve the obvious rows at a glance and
look hard at the rest.

## Decisions (Sten, 2026-12-09)

1. **Handlers get clean values.** Envelopes are unwrapped before anything else sees the row:
   `RowResult->output` holds the plain values, the new `RowResult->metadata` the per-field
   metadata. (Replaces 42 §9 Q3 "the handler receives the raw envelopes" for the generate side,
   where nothing has shipped yet.)
2. **Solaris never stores metadata after the write** (42 §4.4 stands). Devs who want it keep it
   through what exists: `afterWritten()` gets it on `WrittenRecord->metadata`, a handler on
   `RowResult->metadata`. No separate metadata sink — a second channel for the same data. The docs
   get a "Keep the metadata" recipe. Metadata of rows that failed or were excluded in a review is
   not written anywhere.
3. **`->fieldMetadata()` without arguments means `EvidenceMetadata::make()`**, on `AiGenerator`,
   `AiGenerateAction` and — for parity — `AiFormAction`. Any preset, custom `FieldMetadata` or
   closure can still be passed; nothing is on by default.
4. **The review shows it, the reviewer decides.** A badge next to each value in the review table
   (reasoning as tooltip), all metadata in the row modal, and a **Needs attention** tab. No row is
   excluded automatically.

## API

| Where | Member | Notes |
|---|---|---|
| `AiGenerator` | `fieldMetadata(FieldMetadata\|Closure\|null $metadata)` (argument optional) | not called → no metadata requested (as today); called without argument → `EvidenceMetadata::make()`; `null` turns it off |
| `AiGenerator` | `fieldMetadataInstructions(Closure\|string\|null)` | as on `AiFormAction` |
| `AiGenerateAction` | `fieldMetadata()`, `fieldMetadataInstructions()`, `fieldMetadataBadge()` | forwarded to the generator; badge closure as on `AiFormAction` |
| `AiFormAction` | `fieldMetadata()` | parameter becomes optional (→ evidence); backwards compatible |
| `RowResult` | `public array $metadata = []` | field => metadata array; `[]` without metadata |
| `WrittenRecord` | `$metadata` | now filled on the generate side (was always `[]`) |
| `SolarisStagedRecord` | `metadata` (json, nullable) | new column; cast to array |
| `FieldMetadata` | `needsAttention(array $metadata): bool` | default `! startsSelected($metadata)` — reuses the vocabulary's cases (Derived, Low) |

"No argument" needs a sentinel default, since `null` already means off; `func_num_args()` inside
the setter is the simplest.

## Behaviour

### Generating (part A)

- **Schema.** With metadata on, every field of the row schema is wrapped in the
  `{value, ...metadata}` envelope by the existing `FieldMetadata::wrap()`: per-row and
  from-scratch calls wrap the row's properties; batched calls wrap the properties inside
  `records[].items` (`RecordsSchemaBuilder`). The row identifier (`_index` / `_row`) is never
  wrapped. The prompt gets `promptFragment()`, as on the form side.
- **Unwrap first.** Each returned record is unwrapped with `FieldMetadata::unwrap()` before
  reconciliation, sanitizing and writing. A malformed envelope becomes a null value, which the
  existing completeness rule turns into a failed row (`incomplete answer: missing …`). The evidence
  preset tells the AI to return null for an unsupported value; on an import that is a failed row
  with that reason, which is the point.
- **Where it goes.** `RowResult->metadata` for handlers; `WrittenRecord->metadata` for
  `afterWritten()` hooks; collected results unchanged (a hook may return it).
- **Queue.** A class `FieldMetadata` travels in the run config (`BatchRunConfig`,
  `StagedRunConfig`); a closure metadata is rejected for `runQueued()` / `stageQueued()` like
  other closures, unless a `reviewUsing()` configurator restores it.
- **Single structured call** (`AiGenerateAction` with `->outputSchema()`, no rows): out of scope —
  the handler gets the raw decoded response as today.

### Reviewing (part B)

- **Staging** stores each row's metadata on `solaris_staged_records.metadata`. A **refine** turn
  sends the same wrapped schema; a revised row's metadata replaces the old one, an untouched row
  keeps its own. Failed rows have none.
- **Review table:** next to each proposed value a small badge from `FieldMetadata::badge()`
  (vocabulary colour + label, e.g. *Derived*), reasoning in the tooltip when the preset asks for
  it. **Row modal:** a badge per field plus every metadata key, in the proposed values section.
- **Needs attention tab**, after Ready: rows with at least one field for which
  `needsAttention()` is true (evidence *Derived*, confidence *Low*). Only shown when the run has
  metadata. Previous / Next follow it like any tab. Its count is in the badge.
- A run without metadata looks exactly as today.

## Testing

- Generator: schema wrapping (per-row, batched, from scratch), unwrap before sanitize/write,
  `RowResult->metadata`, `WrittenRecord->metadata`, malformed envelope → failed row, no-arg
  default is evidence, `null` off, queued class metadata survives, closure rejected on the queue.
- Staging / refine: metadata stored per row; refine replaces it for revised rows only.
- Review: badge rendering and tooltip, modal shows every key, Needs attention tab (counts,
  filtering, navigation), hidden without metadata.
- `AiFormAction::fieldMetadata()` with no argument → evidence.

## Docs

- `ai-generator.md`: "Field metadata" section (wrapping, unwrap, `RowResult->metadata`,
  `WrittenRecord->metadata`, queue rules) and the **Keep the metadata** recipe with an
  `afterWritten` example.
- `ai-generate-action.md`: the setters and what the review shows.
- `ai-form-action.md`: no-argument `fieldMetadata()`.
- CHANGELOG; migration note for the new `metadata` column.

## Non-goals

- Storing metadata after the write (decision 2).
- Excluding or pre-selecting rows from metadata (decision 4).
- Metadata on the single structured call path.
- `annotateFields()` on the generate side — there is no form to annotate.

## Plan

Two parts, each its own branch and merge: **A** generating (setters, wrap/unwrap, RowResult /
WrittenRecord, queue), then **B** reviewing (column + migration, refine, table badges, modal,
Needs attention tab). The tester's user imports get `->fieldMetadata()` after part B.

## Deviations / implementation notes

### Part A

- **Completeness rule.** The spec assumed an existing completeness rule on the generate path; it
  only existed on refine turns (`StagedRowRefinement`, key presence only). With field metadata on,
  a new internal `FieldEnvelopes` opens every returned record: a **required** field (non-nullable
  `forModel()` column, or a `->required()` key of `->schema()`) whose unwrapped value is null or
  missing fails the row with `incomplete answer: missing <field>` (not an error). Nullable fields
  may be null. Runs without metadata are unchanged. On refine such an answer becomes a failed
  answer for that row.
- `RowTerminal::writeRow()` gained `array $metadata = []`; `BatchProcessor` takes an optional
  `FieldEnvelopes` and unwraps in reconcile / writeAll / processOne.
- `AiGenerator::fieldMetadataInstructions()` closures receive the run's `$userInput` array (the
  generator has no Filament injection); they are resolved to a string when stored on a staged run.
- The action setters live in a shared `HasFieldMetadata` trait (AiFormAction and AiGenerateAction).
  AiGenerateAction resolves a closure with Filament injection + `$userInput`: one returning a preset
  travels to the queue, one returning an array of keys is a `ClosureFieldMetadata` and does not.
- Queue: `BatchRunConfig::$fieldMetadata` (null for a closure), `StagedRunConfig::$fieldMetadataInstructions`
  and restore part `fieldMetadata`.

### Part B

- Migration `add_metadata_to_solaris_staged_records_table` (no-op when the column exists; the create
  stub has it). A ready row stores `metadata` (`null` when empty); failed rows none.
- Refine: `FieldEnvelopes::openResponse()` returns the metadata by `_row`; an updated row's metadata
  is replaced (null when the answer carried none), other rows keep theirs.
- **Approve passes the staged metadata on.** Commit (inline and queued) feeds each staged row's
  metadata into `WrittenRecord->metadata` / `RowResult->metadata`, so the "Keep the metadata"
  recipe works after a review too. Nothing is written by Solaris itself.
- The review reads the run's `FieldMetadata` from its encrypted stored config
  (`AiGenerator::stagedFieldMetadata()`), not from a new marker. A closure metadata (not stored)
  or an unreadable config gives no badges and no Needs attention tab; the metadata keys still show
  in the row modal.
- Badges use the metadata's own `badge()` everywhere; `AiGenerateAction::fieldMetadataBadge()` is
  stored but unused (the review page has no action to ask). The reasoning tooltip is a `title`
  attribute on the badge.
- Needs attention: shown only when the run has a stored metadata class and at least one staged
  row with metadata; counts and filters **non-excluded** rows (failed rows have no metadata);
  matching keys are computed in PHP per request and applied as a `whereIntegerInRaw` on the table
  query, so Previous / Next follow it.

