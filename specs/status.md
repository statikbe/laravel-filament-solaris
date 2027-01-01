# Implementation status & open work

> Working index of what is built, what is next, and what is deliberately parked.
> Companion to [`missing-features.md`](missing-features.md) (the raw backlog) and the
> numbered specs in this directory. Architecture diagrams live in
> [`../documentation/architecture.md`](../documentation/architecture.md).
>
> **Last reviewed:** 2026-12-30.

## Repo state

| | |
|---|---|
| Suite | 3148 Pest tests (2027-01-01), PHPStan level 5 |
| Numbered specs | 73 in `specs/` |
| Release | 0.7.0 (2027-01-01), on GitHub and Packagist |
| In use | Manabi (photo import with review, since 0.5.1) |

---

## Roadmap to 1.0

Agreed 2026-11-23. Everything since 0.4.1 sits under CHANGELOG *Unreleased*.

1. **Terminal + config redesign** — per-row collection in `BatchProcessor`, the terminal set
   (write / handler / fan-out), mode-scoped config objects ([spec 41](41-handler-terminal-and-agent-reuse.md)
   §4.6, breaking change accepted), queue options, spec 42 step 5 write-back hook (done in spec 51).
   Progress: spec 50 ✅, spec 51 ✅, spec 52 ✅ (`Handle` destinations; spec 41 §7 steps 3-4 partly
   done: handler terminal and per-row `RowResult`), spec 53 ✅ (one call per row), 54 ✅ (queue plumbing), 55 ✅ (retries, merged), 56 ✅ (collected results + completion message, merged). Roadmap step 1 is complete. Then spec 57 ✅ (cleanup, merged) and spec 58 ✅ (fakes, merged 2026-12-04); next is spec 39. Release 0.5 is postponed until needed (Sten, 2026-12-04). Renumbered 2026-11-30: 54 = queue plumbing (✅ implemented on branch
   `feature/queue-plumbing`, since merged); 55 = retries (decided: retry the failed step in place, inline and
   queued, backoff waited in between); 56 = `collectResults` + `completionMessage`.
2. ✅ **Spec 58** — fakes on laravel/ai's `Agent::fake()` / `Image::fake()` / `Transcription::fake()`,
   a native `AiGenerator::fake()`, no fake branches in production code, a shared AI-call helper.
   Merged 2026-12-04.
3. ✅ **Release 0.5.0 and 0.5.1** — 2026-12-30. Used in Manabi the same day; the findings are in
   [spec 67](67-findings-from-manabi.md) and set the order under *Next releases* below. Still to try:
   knxcou and Pacioli.
4. **[Spec 39](39-conversational-preview-exploration.md)** — `refine()` through `AiGenerator` and
   continuing conversations via `RemembersConversations` (now unblocked: laravel/ai 1.4.2 rehydrates
   attachments), shared conversational + preview, staging store. Slice 1 ✅
   [spec 59](59-review-generated-rows.md) (review generated rows before writing; merged to `main`).
   Slice 2 ✅ [spec 60](60-review-page-and-queued-staging.md) (review page, queued staging,
   configurators; merged + pushed). Review UX round from browser testing (2026-12-07/09, merged +
   pushed): all-errored runs not staged, row Previous / Next, fresh runs open on the review page,
   tabs with counts, scrolling overlay, problems table. [Spec 61](61-field-metadata-on-generate-side.md)
   ✅ (field metadata on the generate side + review badges / Needs attention). Spec 62
   (`RowRejected` + context-column guard, MF #18/#19). [Spec 63](63-edit-staged-rows.md) ✅
   (editing staged rows by hand; implemented 2026-12-09 on `feature/edit-staged-rows`, not
   merged). [Spec 64](64-apply-guidance-to-all-rows.md) ✅ ("re-run all with this guidance":
   Apply to all rows; implemented 2026-12-09 on `feature/guidance-rerun`, not merged). The
   one-row-at-a-time slice is largely covered by the row modal's Previous / Next, the tabs and
   editing (specs 61–63); what is left of it is polish. Next: the form side of 39.
5. **Guidance re-run seam** (spec 41 §7 step 7) and **presets parity on the generate side**
   (spec 35 Part A); then the deferred headless batch/queued docs, once the API is stable.
6. **Release 1.0.**

Track B (consumer-driven) and Track C (backlog) are picked up alongside, as needed.

### Next releases

Proposed 2026-12-30, after using 0.5 in Manabi. "F" numbers are the findings in
[spec 67](67-findings-from-manabi.md). A topic without a spec gets one just before it is built.

| Release | Topic | Spec |
|---|---|---|
| **0.5.2** ✅ | Extract an unknown number of records (F2), uploads in `AiGenerator` (F11), docs publish tag (F3) | [68](68-extract-records-and-uploads.md), released |
| **0.6** ✅ | Show the attachment in the review (F9) and delete files when a review closes (F7); design together | [69](69-files-in-the-review.md), released |
| **0.7** ✅ | Private run data (F5), queue a class handler without source rows from `AiGenerateAction` (F4), fixed attributes on created records (F6) | [70](70-run-data-queued-handlers-fixed-attributes.md), released |
| | The preview chat through `AiGenerator` | [72](72-continue-conversation.md), released |
| | Labels for schema fields (F8), a reason in the failure notification (F10) | [71](71-field-labels-and-failure-reasons.md), released |
| **0.8** | Strict schemas and provider options | [73](73-strict-schema-and-provider-options.md), merged, not released |
| | Repeater as a target field, nested ones included | [66](66-repeater-target-fields.md), merged, not released |
| | Updating existing repeater items in place | [74](74-update-repeater-items.md), merged, not released |
| | Presets on the generate side | [75](75-presets-on-the-generate-side.md), in progress |
| **0.9** | Text-to-speech: a queued action and a headless call that store to a disk or media collection, with usage events and fakes. `AiCaller` does not report `AudioResponse` usage today | none yet |
| **Later** | Translatable fields: translate from one locale to another with the Lara Zeus locale switcher; JSON columns in `forModel()` | none yet |
| | Builder / content blocks; builds on specs 66 and 74 | 66 §7 only |
| | Reopening an earlier preview chat, when someone needs it: whose chat it is, and what if the record changed | none yet |
| | `AiGenerator`: ask the rows and the destination instead of checking their class (about 50 checks) | none yet |
| | Setup: an install command (config, migrations, theme `@source` check) | none yet |
| | Docs: `retry_after` and worker timeouts against AI timeouts and retry waits | none yet |

**Order (Sten, 2027-01-01):** presets, then the class checks in `AiGenerator`, text-to-speech, Builder. The form
side of spec 39 is done with specs 72 and 75.

---

## Track A — the AiGenerator arc

Umbrella: [`36-ai-generator-service.md`](36-ai-generator-service.md). Extract the AI
orchestration engine out of the Filament actions into a headless `AiGenerator`, so
generation is callable from a controller, a listener, a command or a queue worker.

**This track is a real sequence** — each piece depends on the one before it.

| Piece | Status | Notes |
|---|---|---|
| `AiGenerator` owns single + batch, inline + queued (specs 36–38) | ✅ merged | The action is a thin translator; `ProcessChunkJob` shares `RecordWriter` / `RecordsSchemaBuilder` with the inline path |
| Sanitizers — parity port 1 ([spec 40](40-sanitizers.md)) | ✅ merged | Closed the stored-XSS gap on record write-back; `AiFormAction` moved onto the same `Sanitizer` abstraction |
| Route `AiFormAction`'s AI call through the service ([spec 48](48-aiformaction-routing.md)) | ✅ merged + pushed (2026-11-23) | `HasPromptPipeline` builds an `AiGenerator` and calls `runInline()`; the form fake runs through the single-call seam; `conversational()` single calls cover the conversational arm. Removed protected `runFakePipeline()` / `createAgent()` (see CHANGELOG). `refine()` followed in [spec 72](72-continue-conversation.md) |
| Presets on the generate side — parity port 2 | in progress, [spec 75](75-presets-on-the-generate-side.md) | Spec 35 Part A, postponed out of spec 40. `tools()` already exists on the service |
| Conversational + preview as shared capabilities ([spec 39](39-conversational-preview-exploration.md)) | 🔧 in slices | Approach A + staged-write-on-approve settled. Slice 1 = spec 59 (generate side), slice 2 = spec 60 (review page + queued staging), then the review UX round and spec 61. Next: hand editing, guidance re-run, one-row review, the form side |
| Review generated rows before writing ([spec 59](59-review-generated-rows.md)) | ✅ merged + pushed | `AiGenerateAction::withPreview()` / `->previewSlideOver()`; headless `stageInline()` / `refine()` / `commit()` / `discard()`; `solaris_staged_records`; `ReviewStagedRun` component + `HostsStagedReview`; staged pruning window. Browser-checked 2026-12-07/09 in `../filament4-tester` |
| Review page, queued staging, configurators ([spec 60](60-review-page-and-queued-staging.md)) | ✅ merged + pushed | `StagedRunConfigurator` (`configure()` / `canReview()`) via `->reviewUsing()`; encrypted `StagedRunConfig` + `fromStagedRun()` / `stagedRunOptions()` with a fail-closed restore check; `stageQueued()` + `Staging` + ready notification (`batch_tracking.review.notify`); queued approve (`CommitStagedChunkJob`, `commit()` returns `BatchSummary\|SolarisBatchRun`); plugin `->reviews()` index + review page, tenant-bound; queued previews on the action; tools on plain queued runs via a configurator. Browser-checked 2026-12-07/09 in `../filament4-tester`. Next slices: hand editing, re-run with guidance, one-at-a-time review, the form side of 39 |
| Editing staged rows by hand ([spec 63](63-edit-staged-rows.md)) | ✅ implemented (2026-12-09), branch `feature/edit-staged-rows`, not merged | Row modal inputs from the run's stored schema (`AiGenerator::stagedRowEditor()` → internal `StagedRowEditor`), validated + sanitized on save, changed fields only; `edited_fields` column (new migration); Edited badge replaces metadata, history entries `kind: edit`; failed → Ready when complete; refine sends `_edited` and keeps those fields. Closure sanitizers without a configurator → read-only. Browser check pending |
| Apply guidance to all rows ([spec 64](64-apply-guidance-to-all-rows.md)) | ✅ implemented (2026-12-09), branch `feature/guidance-rerun`, not merged | **Apply to all rows** next to Submit review: the message to every non-excluded row on the current tab + search, confirmation with rows and calls (`AiGenerator::stagedRefineCalls()` from the stored config). Relay: `ReviewOperation::RefineAll` with the row ids → `AiGenerator::refineAll()`, which re-checks them against the run. Message = each row's comment (after its draft), no `## Reviewer message`; history entries `scope: all`. The one-row-at-a-time slice is largely covered by specs 61–63. Browser check pending |
| Field metadata on the generate side ([spec 61](61-field-metadata-on-generate-side.md)) | ✅ merged + pushed (2026-12-09) | `->fieldMetadata()` on `AiGenerator` / `AiGenerateAction` (no argument = evidence, also on `AiFormAction`); envelopes unwrapped before sanitize/write; `RowResult->metadata`, `WrittenRecord->metadata`; staged `metadata` column, refine keeps it; review badges + row modal + Needs attention tab; config value objects read payloads stored before a new property (`UnserializesWithDefaults`). Solaris never stores metadata after the write |
| Handler terminal, agent reuse, per-row attachments ([spec 41](41-handler-terminal-and-agent-reuse.md)) | ✅ decided | Decisions taken 2026-09-24 (§6); decision 3 (definition/run split) reversed 2026-10-14. Step 1 of its §7 sequencing is now spec 43 |
| Per-field selection in the preview — spec 42 step 1 ([spec 44](44-per-field-selection.md)) | ✅ merged | Plumbing generic (keyed by preview item), enabled on `AiFormAction` only. Selectable fields are read from the action's config on accept, never from client state |
| Per-field metadata core — spec 42 step 2 ([spec 45](45-field-metadata-core.md)) | ✅ merged | `FactorySchema` + `FieldMetadata` envelope wrap/unwrap (reusable presets via subclass + `::make()`), `->fieldMetadata()` / `->fieldMetadataInstructions()` / `->afterFieldsWritten()`, info-icon tooltip in the preview. Preview state is `#[Locked]`; selection lives in `solarisPreviewSelected`; Accept writes only target fields. Tooltip a11y + JSON length cap done in spec 46. Deferred: client `filledLabels` on non-selectable Accept, non-array metadata TypeError, tests for dictation Accept + real refine wrapping |
| Metadata presets, badges, seeded selection — spec 42 step 3 ([spec 46](46-metadata-presets.md)) | ✅ merged | `EvidenceMetadata` / `ConfidenceMetadata` on a `VocabularyMetadata` base (`MetadataVocabulary` / `ConfidenceBand` enum contracts, shipped `Evidence` / `ConfidenceLevel`), `->fieldMetadataBadge()`, badges in the preview, selection seeded from metadata (`startsSelected()`), closures on `fieldMetadata()` / `fieldMetadataInstructions()`. Deviation: no `minimum`/`maximum` on the confidence schema — scores clamped to 0..1. Deferred minors: test enums in the global namespace, `ReflectionEnum` rebuilt per call, near-tautological footer test, strict `!==` on round-tripped floats, `$userInput` in the instructions closure untested, `getPreviewBadges()` public |
| Field annotations — spec 42 step 4 ([spec 47](47-field-annotations.md)) | ✅ merged + pushed (2026-11-22) | `->annotateFields(bool\|Closure)` on `AiFormAction`: metadata shown as form `hint()`s after direct write and preview Accept. Stored in locked `$solarisFieldAnnotations` on the host trait (+ the field's post-cast state); re-applied each render on *template* fields via a self-lookup closure (repeater items are clones); clears when the field is edited; merges with the consumer's hint; never persisted |
| Reusable generators — `setUp()` hook + reuse docs ([spec 43](43-reusable-generators.md)) | ✅ merged | Replaces the reversed split. No breaking change |
| Single-call `forModel()` / `sanitize()` + batch-only guard ([spec 49](49-single-call-formodel-sanitize.md)) | ✅ merged + pushed (2026-11-23) | Closes the open "`runInline()` without a write terminal silently ignores `forModel()`/`sanitize()`" question (found in the spec 43 review). Guard is a stopgap for spec 41 §4.6 (mode-scoped config objects) |
| `AiGenerator` run API: `inputRows(Rows)` / `resultsTo(Create\|Update)` / `Inline` / `Queued` ([spec 50](50-generator-run-api.md)) | ✅ merged + pushed (2026-11-25) | Roadmap step 1, first of specs 50–53. Breaking for `AiGenerator`; `AiGenerateAction` API unchanged. Replaces spec 49's guard |
| Per-row collection + `afterWritten()` / `afterChunkWritten()` ([spec 51](51-per-row-collection-and-after-written.md)) | ✅ merged + pushed (2026-11-29) | Roadmap step 1, second of specs 50–53; also spec 42 step 5. `BatchProcessor` collects per-row results through a `RowTerminal`; hooks on `Create` / `Update` and `AiGenerateAction`, inline and queued; `hook_error` problems in the report |
| `Handle` destinations: `Handle::using()` / `Handle::bulk()` + action `->handleUsing()` per row / `->handleChunkUsing()` ([spec 52](52-handle-destinations.md)) | ✅ merged (2026-11-30, not pushed) | Roadmap step 1, third of the spec 50-54 series. `HandlerTerminal` behind `RowTerminal`; `RowResult` DTO; custom `->schema()` works batched; class handlers queue; a throwing handler fails the row. Next: spec 53 (one call per row) |
| One call per row: `Rows::from()->onePerCall()` + per-row `->attachments()`, one job per row, action `->onePerCall()` / `->rowAttachments()` ([spec 53](53-one-call-per-row.md)) | ✅ merged (2026-11-30, not pushed) | Roadmap step 1, fourth of the spec 50-54 series. `PerRowSource`, `BatchProcessor::processEach()`, single-record prompt, no envelope; per-row file problems fail only that row. Next: spec 54 |
| Queue plumbing: `Queued::on/connection/throttle`, action + plugin + config queue options, upgrade-safe jobs, per-row job-level failures ([spec 54](54-queue-plumbing.md)) | ✅ merged (2026-11-30, not pushed) | Roadmap step 1, fifth of the series. Shared throttle per key with a retry window and a never-write-twice guard. Provider `Retry-After` handling: done in spec 55 |
| Retries: `Inline` / `Queued` `->retries()`, `Handle::...->tries()->backoff()->retryWhen()`, action `->retries()` / `->handlerTries()` / `->handlerBackoff()`, `NotRetryable` / `RetryDecider`, `Retry-After`, worker usage events ([spec 55](55-retries.md)) | ✅ merged (2026-12-01, not pushed) | Roadmap step 1, sixth of the series. Retries the failed step in place (AI call or handler), laravel/ai's retry rule, `batch_tracking.retries.max_wait`. Next: spec 56, then release 0.5 |
| Collected results + completion message: `->collectResults()` on `Create` / `Update` / `Handle` and the action, `solaris_batch_results` table with a morph `subject`, `BatchSummary::$results` / `$message`, `->completionMessage()` ([spec 56](56-collected-results-and-completion-message.md)) | ✅ merged (2026-12-02, not pushed) | Roadmap step 1 complete. Opt-in; the results table is a standard package migration (spec 57) |
| Cleanup: bug fixes (image storage, refinement tools, `withTools`, parallel tests, actual provider/model + `invocationId` on events), 0.4.x queue-payload upgrade code removed, run meta always written, dead code, `AiGenerateAction` single call + validation through `AiGenerator`, preview rejected up front ([spec 57](57-cleanup.md)) | ✅ merged (2026-12-02, not pushed) | Breaking: `forModel()` + handler single call gets `RowResult[]`, drain 0.4.x queues, `toFormValueFromFile()` signature |
| Fakes on laravel/ai's fakes ([spec 58](58-fakes-on-laravel-ai.md)) | ✅ implemented (2026-12-03, branch `feature/fakes`, not merged) | Per-action fakes routed through laravel/ai's fakes by calling class, `AiGenerator::fake()`, stray-call protection, no fake branches in production code, one AI-call helper (`AiCaller`). Breaking test-API changes in CHANGELOG. Provisional rulings for Sten: generic error notification under fake errors, image fake's stored path dropped, empty-source check under the fake. Next: spec 39 |
| ~~Headless docs for the batch + queued surface~~ | ✅ done in [spec 50](50-generator-run-api.md) | `documentation/ai-generator.md` now documents the batch + queued run API |
| ~~Service-native `AiGenerator::fake()`~~ | ✅ done in [spec 58](58-fakes-on-laravel-ai.md) | The `responseGenerator()` seams are removed |

### Known gaps in the routing step (no spec covers these yet)

Found while sequencing [spec 42](42-field-metadata-and-selection.md) §7, 2026-09-18:

- ~~**The form fake would be silently bypassed.** `AiGenerator::responseGenerator()` is typed
  as a *batch* seam (`Closure(array): BatchResponse`) and is only consulted by
  `InlineRunner`; the form path records its own calls inside `HasPromptPipeline`. Routing
  `AiFormAction` through `runSingleStructuredCall()` would leave `AiActionFake` seeing
  nothing. **This is the one that has to be solved before routing, not after** — it is how
  every form-action test asserts.~~ Resolved in [spec 48](48-aiformaction-routing.md) (see its "Correction to `status.md`": this bullet was framed backwards).
- ~~**The service cannot accept factories.** `runSingleStructuredCall()` hardcodes
  `configure($prompt, [], $schemaResolver)`. Spec 39 names "factory-schema support on the
  service" as in-scope but leaves the shape undecided (service setter vs. action-side
  closure conversion). Spec 42 §7 resolves to build that conversion first, standalone —
  done in spec 45 as `FactorySchema::resolver()`; the service still has to accept it.~~ Resolved in [spec 48](48-aiformaction-routing.md).
- **`runPipeline()` serves both arms**: the fork was avoided by `AiGenerator::conversational()`, so both arms take one path.
- Smaller deltas (throw-vs-null, prompt logging): resolved in spec 48.
- **Docs contradict each other on ordering:** spec 39 §"recommendation" puts the preset
  parity port *before* routing; the table above puts it after. (Spec 41 §6.7 is now resolved:
  its reuse step — now spec 43 — goes before routing; handler + fan-out after.)
- **Combined order across specs 41 / 42 / 39** (agreed 2026-09-24, detail in spec 41 §7):
  (1) spec 43 (reusable generators, replacing 41's reversed split) ∥ spec 42 steps 1–4;
  (2) `AiFormAction` routing, consuming 42's wrap/unwrap collaborator; (3) the `BatchProcessor` per-row
  collection step, built once, then 42's write-back hook + 41's handler/fan-out terminals;
  (4) spec 39's preview, including its own staging store (table / JSON column / cache).

---

## Track B — consumer-driven API gaps

Not sequenced. Each is real friction found by pressure-testing the package against an
actual application; each is picked up when a consumer needs it.

### knxcou — [spec 35](35-aigenerateaction-parity-and-plausibility-review.md) Part B

Spec 35's own advice still stands: prototype the `handleUsing()` version in the consuming
repo first, and let the friction confirm which of these earn their place. Spec 41 §2 notes
a reason to wait. Checked 2026-12-31: knxcou uses Solaris 0.4.1 for its anomaly check, one headless
call whose result it saves itself, and needs none of the gaps below today.

- `upsertRecords(uniqueBy: […])` — write-back is create *or* update; there is no
  `updateOrCreate` into a different model on a composite business key, so re-running
  duplicates rows.
- `recordAttributes(array|Closure)` — done as `fixedAttributes()` in 0.7, in a basic version
  ([spec 70](70-run-data-queued-handlers-fixed-attributes.md)). Was: no way to merge constant or derived
  attributes (an FK, a context key) into each written record.
- `identifyBy(string)` — reconciliation keys on the PK or `_index`; a business identifier
  would let synthetic rows round-trip naturally.
- Inexact option matching for enum columns — *maybe*. Structured output already constrains
  enum values; revisit only if enum echoes fail in practice.
- ~~Headless runner~~ — resolved by the AiGenerator arc.

### Pacioli — [spec 41](41-handler-terminal-and-agent-reuse.md)

Mostly delivered: handler as a real terminal, per-row and queueable (specs 52–53), reusable
generators (spec 43), handler results in the run outcome (collected results, spec 56), queue
targeting and throttling (spec 54), retries (spec 55), guidance re-run in the review (spec 64).
Still open from spec 41: per-row attachments beyond `rowAttachments()` as needed. Next step: try
0.5.0 in Pacioli and log what still rubs.

---

## Track C — backlog and housekeeping

- **Streaming / broadcast responses** (MF #3, P1). Open question is whether streaming
  structured output is feasible at all under a JSON-schema constraint.
- **Cross-session conversation persistence** (MF #11). Needs a `solaris_conversations`
  morph table. The upstream gap is closed: laravel/ai 1.4.2 rehydrates attachments.
  Overlaps spec 39 and spec 41 §3.4.
- ~~**Carry tools to queued workers.**~~ Closed by [spec 60](60-review-page-and-queued-staging.md):
  a `->reviewUsing()` configurator restores the tools on every job. Without a configurator
  tools are still dropped on queued runs (documented in `ai-generator.md`).
- **Dictation polish** (MF #4, #8). Extra target fields are silently ignored without a
  prompt builder (should warn); button loading states are still `animate-pulse`.
- **Split `ComponentFactory` file methods into opt-in interfaces** (MF #10). Deliberately
  post-1.0 — strictly additive, and the "must implement all 7" pain is already solved by
  the base's defaults.
- **The identifier-echo contract is unverified against a live model** (spec 27). Every
  test of the `## Records` / `## Instructions` echo contract uses a fake.
- **`missing-features.md` #13 is stale** — specs 24, 26 and 27 have all shipped.
- **HTML built in PHP** (`src/`) is not scanned by the app's Tailwind build: use inline styles or
  classes Filament already ships (2026-12-09, the review badge spacing).
- **Full-screen Filament modals don't scroll** (`Width::Screen` has no overflow); the review overlay
  works around it with an inline style. Possibly worth reporting upstream.
