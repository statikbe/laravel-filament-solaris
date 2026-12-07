# 60 — Review page, queued staging and review configurators (spec 39, slice 2)

> **Status:** Implemented (2026-12-07, branch `feature/review-page`, not merged). Design approved
> 2026-12-06. See [Deviations / implementation notes](#deviations--implementation-notes).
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

## Deviations / implementation notes

Implemented 2026-12-07 in eight tasks (`31639ae..HEAD` on `feature/review-page`), each with one review
fix round. Suite 1839 → 2054.

**Serialised config (Decision 1)**

- The generator config is a `StagedRunConfig` (final readonly), stored **encrypted with the app key**
  in `meta.review.config`, so the PHP object cannot be tampered with before it is unserialised. It
  holds the closure-free spec 54 `BatchRunConfig`, the resolved prompt, the rows mode (scratch /
  batched / per row, per-call size, context columns, record count), whether the destination was
  stored, run-level attachments, class sanitizers, a class completion message, and, as the trusted
  copies: the configurator, the restore requirements (`restoreParts`, `restoreSanitizers`, plus the
  prose `restore` / `blockers` lists), the run id, and the Filament tenant.
- `meta.review` also keeps plain hints (`configurator`, `restore`, `blockers`, `tenant`) so the
  Reviews index can pre-filter without decrypting. **Hints only narrow**: every decision is taken on
  the encrypted copy; a configurator or tenant hint that differs from it refuses everyone; tampering
  with `restore` / `blockers` can only hide a run or make its rebuild fail.
- The run id inside the config binds it to its run: a config copied onto another run is refused.
- `fromStagedRun()` uses `new static`, so it must be called on the base `AiGenerator` (a subclass
  whose `setUp()` sets the destination or rows would throw). `stagedRunOptions($run)` rebuilds the
  `Inline` options (AI retries, completion handlers, failure report, class completion message).
- Frozen at staging: View prompts are rendered and from-scratch closure prompts are called (more than
  once) and stored as text. Provider and model are stored resolved, so `AiCallDescriptor->provider`
  shows the resolved value. Not restored: `forUser()` and the Livewire component.
- **Blockers** (not rebuildable even with a configurator): a closure completion message, per-row
  attachments on a `Handle` destination, and a config that cannot be stored (a non-serialisable
  sanitizer or schema object, no app key). `stageInline()` never rejects (the overlay rebuilds from
  the action), it only records them.

**Fail-closed rules**

- Access: when the meta names a configurator but the config is missing, unreadable (e.g. a rotated
  key without `APP_PREVIOUS_KEYS`), not a staging config, from another run, or names a different
  configurator, `canReview()` refuses everyone, the stager included. Only a run whose meta names no
  configurator falls back to stager-only.
- Restore check (`assertRestored()`, ruling below): after `configure()` every rebuild checks that each
  restore requirement is met and that the destination type (Create / Update / per-row / per-chunk
  Handle) is unchanged, and throws otherwise. Queue jobs fail before their AI call with nothing
  written. It confirms **presence, not equivalence**: a weaker or empty (`sanitize([])`) sanitizer
  passes, and any attachment satisfies the attachments part (documented).

**Access (Decision 2)**

- `SolarisBatchRun::canReview()` is the single policy. With a trusted configurator its `canReview()`
  decides entirely (the stager is not let in automatically); without one, stager-only. It runs on
  every request (page hydrate, each index render and poll) and is not cached across requests.
- **Ownerless runs are reviewable with a configurator** (ruling below): `ensureReviewer()` refuses a
  run without a user only when it has no trusted configurator; a guest is always refused in the UI.
- **Participant = acting user**: the refine conversation's participant is `forUser()` or the signed-in
  user, so a colleague continues the run's single conversation with their own turns, and whoever
  refines first starts it. A refine is stateless only when nobody acts as a user.
- The action's overlay and unfinished-reviews step stay the stager's (scoped by `user_id`, HMAC with
  the user); the step is additionally filtered by `canReview()` and the tenant. Colleagues use the
  Reviews index.

**Queued staging**

- `stageQueued()` checks before any run row: destination, `validateRun(queued)`,
  `ensureRebuildableFromRun()`, a storable config, then dispatches the usual jobs. Each staging job
  rebuilds through `fromStagedRun()` (configurator applied, `configure()` once per job). A job whose
  run is not in the matching mode (staging vs write) does nothing.
- Staged: no completion handlers and no `SolarisBatchCompleted` event (they wait for the approve).
  Failed: `SolarisBatchCompleted(Failed)`, and the staged failures are copied into the problems so
  the failure report matches `run.failed`.
- Notifications go to the stager only, through `NotifyOnStagedRun` (not a completion handler),
  switched by the new **`batch_tracking.review.notify`** (default `true`), independent of
  `completion.notify` (ruling below). The link comes from `StagedRunReviewUrl`: an app resolver, else
  the plugin page (`ReviewRun::urlFor()`, which resolves panels and the run's tenant itself, so it
  works in the worker). `resolveUsing(null)` therefore means "back to the plugin page".
- Plain `runQueued()` with a configurator carries the encrypted config in the job payload
  (`BatchRunConfig::$rebuildConfig`), never in the run's meta, so it never looks reviewable. With a
  configurator the closure guards are lifted (the configurator restores them); a closure completion
  message is still rejected. The job's own copy of the user input wins over the run's meta.

**Queued approve (Decision 5)**

- Staging records `meta.staging.mode = queued`; `commit()` branches on it. Before the claim it refuses
  a closure completion message and probes a rebuild (`fromStagedRun()` on the base class), so a run
  the workers cannot rebuild stays `Staged` with nothing dispatched. After the claim
  (`meta.staging.committing`) the non-excluded row ids are fixed and sliced into
  **`CommitStagedChunkJob`s** (at most 100 rows each, in multiples of the staging call size), each
  rebuilt via `fromStagedRun()`, writing through the real destination into a `DatabaseBatchSink`;
  `FinalizeRun` then completes the run as any queued run.
- **Per-chunk deletion** (ruling below): each written chunk's staged rows are deleted right after it is
  recorded, inline and queued, so a failed approve keeps exactly the unwritten rows.
- `CommitStagedChunkJob`: `tries = 1`, 60-second timeout (below the default `retry_after` of 90). No
  `failed()` hook: a hard-killed worker leaves its rows uncounted (the run still ends `Failed`).
- `exclude()` / `include()` and the table's bulk updates only change rows while the run is `Staged`
  (one conditional update), and the commit jobs write the ids fixed at the claim, so the approve's
  rows cannot change under it.

**Pages (Decision 4)**

- `->reviews()` must be called before the plugin is added to the panel (Filament registers pages and
  routes from `register()`). The plugin's `visible()` gate also closes both pages (ruling below).
- **Index caps / polling**: own runs and configurator-hinted runs are two queries, each capped at the
  500 most recent (`Reviews::$candidateLimit`), with a note when cut off; each candidate is verified
  against the encrypted config. The table polls (10s) only while a listed run is preparing or writing;
  `decryptStagedConfig()` is cached per run instance per request; "started by" users load in one
  query.
- The review page binds to run + reviewer (`#[Locked]`), 404 for a missing, never-staged or
  other-tenant run, 403 otherwise; states preparing / review / not here / writing / failed
  (read-only, with the failure report) / completed / closed. Runs the page cannot rebuild
  (`canBeReviewedHere()`: config stored, no blockers, restore list empty or a configurator) show "not
  here".
- **Tenancy binding** (ruling below): the Filament tenant at staging is stored (trusted copy + hint).
  On a tenant panel the index filters on the current tenant and the page, refine, approve and discard
  refuse another tenant's run; non-tenant runs only on panels without tenancy. There is no headless
  `forTenant()`: a run staged by a command or job has no tenant and is only reviewable on a
  non-tenant panel. The headless API has no tenant check.

**Action (queued previews)**

- **Closure rejection happens at run time**, not configuration time as Behaviour says: a
  closure-gated `->queued()` is only known when the action runs. `stageQueued()` rejects (message
  points to `->reviewUsing()`) before any run row or AI call.
- `->reviewUsing()` is passed to every generator the action builds (inline and queued staging,
  overlay refine and commit, plain `->queued()`, inline runs), so a plain queued action with a
  configurator also gets tools and accepts closures.
- **Resume: page vs overlay.** Resume redirects to the review page only when
  `ReviewRun::canBeReviewedHere($run)` holds **and** `StagedRunReviewUrl::for($run)` gives a URL, for
  inline-staged runs too; otherwise it opens the overlay, also for a queued-staged run (whose approve
  is then still queued, and the overlay closes with the "being written" message). Preparing/writing
  runs show a badge with no Resume or Discard.
- The "preparing" toast is shown only while the run is still `Staging` when `stageQueued()` returns
  (on sync the run is already staged, and the ready notification is in the database).

**Rulings taken during the build (with their cost)**

1. **Configurator inside the encrypted config** and compared with the meta hint. Cost: a meta copy
   is kept for the index and must be verified on use.
2. **Fail closed** when the meta names a configurator that cannot be verified. Cost: a key rotation
   without `APP_PREVIOUS_KEYS` locks everyone out of such runs.
3. **A configurator decides ownerless runs in the UI** (headless queued imports reviewed by a team);
   without one they stay not reviewable in the UI. Cost: configurator authors must handle runs
   without a user.
4. **`batch_tracking.review.notify`**, independent of `completion.notify`. Cost: one more config key.
5. **Fail-closed restore check** for what the restore list says (sanitizers per field, handler, hooks,
   `retryWhen`, tools, prompt, attachments) **and a destination-type guard**. Cost: configurator
   authors get a hard error instead of silent drift.
6. **Per-chunk deletion of written staged rows** (inline and queued). Refines spec 59's "a failed
   commit keeps its staged rows" to "keeps only the unwritten rows". Cost: no record of the written
   subset in the staging table (the run's counts, problems and collected results still show it).
7. **`commit()` returns `BatchSummary|SolarisBatchRun`** (the staging mode decides), documented as
   breaking. Cost: callers reading `->succeeded` must check the type.
8. **The plugin's `visible()` gate also closes the review pages.** Cost: a panel that hides Solaris
   actions also hides its reviews.
9. **Tenant binding** recorded at staging. Cost: a run staged outside tenancy isn't reviewable from a
   tenant panel.

**Known limits, deferred**

- Not browser-checked: the index, the page states and polling, the Resume redirect.
- A retried `FinalizeRun` after `recordStagedFailures()` could duplicate problems (narrow window). On
  the `sync` queue a failing job's writes roll back inside the batch transaction, so the failure
  notification and problems are lost there (real queues unaffected).
- Concurrent jobs may place row-less failures at the same position (readers sort by position, then id).
- The 60-second commit job timeout could be too short for slow handlers with long backoff (consider a
  config key). Draft-comment edits are not conditional on the run being `Staged`.
- The ready notification goes to the stager only, not to the colleagues `canReview()` allows.
- `canReview()` and the config decryption run per candidate on every index render; no cross-request
  cache, by choice (a configurator's decision is never stale).
- Runs staged on this branch before the run id / restore requirements / tenant were added to the config
  are refused or stager-only (unreleased only).
