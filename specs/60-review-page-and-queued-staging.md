# 60 — Review page, queued staging and review configurators (spec 39, slice 2)

> **Status:** Design approved (2026-12-06), not implemented.
>
> **Date:** 2026-12-06.
> **Context:** Second slice of [39](39-conversational-preview-exploration.md), after
> [59](59-review-generated-rows.md). Next slices: editing rows by hand; "re-run all with this
> guidance"; one-row-at-a-time review; the form side of 39.

---

## Why

Spec 59 reviews inline runs only, inside the action's overlay. Big runs need the queue; a review must
be reachable later and by colleagues; and everything that can't be serialised (handler closures,
tools, sanitizer closures) must survive the queue and the page.

## Decisions (Sten, 2026-12-06)

1. **The review page and the queue rebuild the generator from a serialised config** stored on the run
   (option b, like spec 54's `BatchRunConfig`).
2. **A configurator class** — `->reviewUsing(class-string<StagedRunConfigurator>)`:
   - `configure(AiGenerator $generator, SolarisBatchRun $run): AiGenerator` restores what can't be
     serialised (handlers, tools, sanitizers, tenant settings…);
   - `canReview(Authenticatable $user, SolarisBatchRun $run): bool` lets colleagues / teams review;
     without it only the user who staged the run may.
3. **The same configurator restores tools on plain queued runs** (`runQueued()` with
   `->reviewUsing()`), closing the "tools dropped on queued runs" backlog item.
4. **Two plugin pages**, enabled with `FilamentSolarisPlugin::make()->reviews()`, off by default:
   a **Reviews index** (runs you may review, incl. runs still preparing) and a **review page** (the
   spec 59 review screen, full page). Navigation item, group, label and icon configurable.
5. **Approve runs the way the run was staged**: inline staging → inline approve; queued staging →
   queued approve (page shows "writing…", the usual completion notification). Refine always inline.

## API

| Where | Member | Notes |
|---|---|---|
| `Contracts` | `interface StagedRunConfigurator { configure(AiGenerator, SolarisBatchRun): AiGenerator; canReview(Authenticatable, SolarisBatchRun): bool }` | |
| `AiGenerator` | `->reviewUsing(class-string<StagedRunConfigurator>)` | stored on the run |
| `AiGenerator` | `->stageQueued(?Queued $options = null): SolarisBatchRun` | returns the run in `Staging`; `Staged` when ready |
| `AiGenerateAction` | `->withPreview()` + `->queued()` now allowed; `->reviewUsing(...)` | stages in the queue, "preparing your review" notification; "ready for review" notification links to the review page |
| `FilamentSolarisPlugin` | `->reviews(bool $enabled = true)` + navigation setters | off by default |
| `BatchRunStatus` | `Staging` | |
| `AiGenerator::commit()` | on a queued-staged run: dispatches the write and returns with the run `Processing` | |

## Behaviour

- **Serialised config.** At staging the generator config is stored on the run (as for queued runs);
  rebuilding applies the configurator's `configure()` afterwards. A generator with closures and no
  configurator is rejected for queued staging and for the review page — at configuration time, with a
  message pointing to `reviewUsing()`. The action overlay (spec 59) keeps rebuilding from the action.
- **Access.** `canReview()` replaces the "staged by me" rule wherever it applies (index, page, refine,
  approve, discard); without it, stager only. The review page binds the review to run + authorised
  user (no action/page binding — the page is the host).
- **Conversation participant.** The refining user (colleague or stager); a colleague continues the
  run's single conversation, their turns attributed to them.
- **Queued staging.** Same chunks, retries and staging writer as spec 59; the run ends `Staged` with a
  "ready for review" notification (incl. failure counts); a failed staging ends `Failed` with the
  normal failure report.
- **Queued approve.** Writes staged rows in chunks through the real destination on the queue; same
  claim / ownership / allow-list / sanitize-once rules as spec 59; completion notification + failure
  report as a normal queued run; staged rows deleted afterwards.
- **Unfinished-reviews step (spec 59)** also lists `Staging` runs as "preparing…"; Resume on a queued
  run opens the review page.

## Testing

Queued staging end to end (sync queue); configurator restore (handlers, tools, sanitizers);
`canReview()` letting a colleague in and the default stager-only rule; index and review page
(Livewire) incl. security; queued approve; closure rejection; tools on a plain queued run. `pest`,
`pest --parallel`, `composer analyse`, `pint --test` green.

## Docs

Review page + plugin settings; configurators; queued previews; tools on queued runs; CHANGELOG;
`specs/status.md`.

## Non-goals

Editing rows by hand; "re-run all with this guidance"; one-row-at-a-time review; the form side of 39;
queued refine.
