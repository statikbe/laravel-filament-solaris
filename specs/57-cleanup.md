# 57 — Cleanup: bugs, compatibility scaffolding, thin `AiGenerateAction`

> **Status:** Implemented (2026-12-02), branch `feature/cleanup`. See
> [Deviations / implementation notes](#deviations--implementation-notes).
>
> **Date:** 2026-12-02.
> **Context:** After [56](56-collected-results-and-completion-message.md) (roadmap step 1 complete).
> From two read-only audits (compatibility scaffolding; `AiGenerateAction` / dead code / tests) and a
> laravel/ai reuse audit (installed v1.4.2). Next: spec 58 (fakes on laravel/ai's fakes).

---

## Why

Specs 50–56 made `AiGenerator` the engine, but `AiGenerateAction` still runs its own single-call
path, prompt building and validation, and the queue code carries upgrade hacks for 0.4.x payloads.
The package is pre-1.0 (README: minor versions may break), so we break freely; the next release's
CHANGELOG tells users to drain 0.4.x queues before upgrading. This spec also clears the way for
spec 58, which rebuilds the fakes on laravel/ai's `Agent::fake()`.

## Decisions (Sten, 2026-12-02)

1. Scope = the items below (audit items 1–10 plus two small laravel/ai alignments).
2. Breaking the single-call handler payload is fine: `forModel()` + handler now receives `RowResult[]`
   instead of `BatchResponse`.
3. The fake-plumbing merge is **not** in this spec (option a): spec 58 rebuilds the fakes on
   laravel/ai's fakes; spec 57 only adapts the existing fakes as far as item 10 needs.
4. (2026-12-03) **Handler exceptions are `report()`ed** (item 14): once per handler invocation that
   finally fails (after its retries), per-row and bulk, inline and queued. Rows still fail as
   before. `Create` / `Update` write failures are **not** reported (data errors, visible in the
   failure report). `JobInterruptedException` is never reported.

## Bugs

1. **`ImageGenerationAction` storage settings.** `->disk()`, `->directory()`, `->visibility()` are
   honoured on the real path (today only the fake reads them; `TextFactory::toFormValueFromFile()`
   reads config only). Pass the resolved values into the file factory;
   `HasImageGenerationPipeline::resolveStorageVisibility()` is then used.
2. **Refinement keeps tools.** A refinement turn on `AiFormAction` (`HasPromptPipeline::runRefinement()`)
   applies the action's `->tools()`. (Moving `refine()` onto `AiGenerator` stays in spec 39.)
3. **Parallel tests.** `tests/TestCase.php` no longer deletes compiled views in `setUp()`; each
   parallel worker gets its own `view.compiled` path (e.g. keyed by `TEST_TOKEN`).
   `vendor/bin/pest --parallel` is green.
4. **`SolarisAgent::withTools()` shadowing.** Our method overrides laravel/ai's
   `Promptable::withTools(Closure|iterable)`; remove ours and use theirs.
5. **Events report the actual provider/model.** `SolarisResponseReceived` / `SolarisResponseFailed`
   (from `AgentCaller` and `SolarisAction::executeAiCall()`) carry the provider and model actually used
   (`$response->meta`) instead of the requested (possibly array/null) value, plus laravel/ai's
   `invocationId` where available. On failure without a response, the requested values stay.

## Compatibility scaffolding removed

6. **Queued-payload upgrade code.** Remove `__unserialize` from `ProcessChunkJob` (and the trait alias)
   and from `BatchRunConfig`; trim the "older payload" docblocks/comments. Delete
   `tests/Unit/Jobs/UpgradeSafeJobTest.php` and the old-payload halves of other tests; keep (move)
   the round-trip tests for the current shape.
7. **Run meta.** `SolarisBatchRun::start()` always writes `collect_results` and `completionMessage`;
   both parameters become required. Remove the `?? …` "older run" fallbacks in `FinalizeRun` and
   `NotifyOnBatchCompletion` (`attach_failure_report`). `BatchRunConfig::actionClass` becomes a
   required `string`.
8. **Dead code.** `locale.default` (config key, `FilamentSolarisConfig::getDefaultLocale()`,
   `FilamentSolarisPlugin::defaultLocale()`); `AiFormActionFake::forAction()`; the spec 27
   `$row` → `$rows` guard (`guardClosureArgs()` and its `rowAttachments` check); the duplicated tests
   (forModel+schema batch guard, conversational batch guard — keep the dataset versions).
9. **Docs / CHANGELOG.** Remove "jobs queued before an upgrade still run", the
   `ai-generate-action.md` **Migrating:** note, and the "optional migration / upgrade step" framing:
   the results table is one of the standard migrations. The "Upgrading from the flat setters" table
   moves to a CHANGELOG **Breaking** section, together with "drain 0.4.x queues before upgrading"
   and the item 10 payload change.

## Thin `AiGenerateAction`

10. **Single call through `AiGenerator`.**
    - `forModel()` + handler runs as `Rows::generate($count)` + `Handle::bulk(...)`: the handler
      receives `RowResult[]` (breaking).
    - A custom `outputSchema()` single call goes through the generator's single-response path.
    - Delete `executeFake()`, `handleSingleCallResponse()`, `resolveInstruction()`,
      `appendUserContext()`, `appendSingleCallInstructions()`, `stripIdentifierKey()` and the action's
      copies of `resolveSchemaResolver()` / `resolveIdentifierKey()`. `AiGenerateActionFake` is
      adapted so the single-call fake keeps working (`getResponse()` goes if unused).
11. **Validation.** The action keeps only its own rules (exactly one destination, count vs source,
    `rowAttachments`); the rest comes from `AiGenerator::validateRun()` — some messages change to the
    generator's wording.
12. **Small dedup.** One helper wraps the instruction closure (today three:
    `wrapFromScratchInstruction`, `wrapBatchInstruction`, inside `buildBatchInstruction`); a shared
    `baseGenerator()` for `makeFromScratchGenerator()` / `makeBatchGenerator()`; Builder sources go
    through `Rows::from()` (drop the action's own handling in `resolveRecordsSource()`).
13. **Preview mode rejected up front.** `withPreview()` / `conversational()` on `AiGenerateAction`
    throw `InvalidArgumentException` at configuration, not at click time.

14. **Report handler exceptions.** `HandlerTerminal` `report()`s the exception when a handler
    (`Handle::using` per row, `Handle::bulk` per chunk) finally fails after its retries — once per
    failed invocation; a retried handler that eventually succeeds reports nothing. Applies to every
    path through the terminal (inline, queued worker, `AiGenerateAction` handlers incl. the
    `forModel()` single call). Counts and `handler error: …` failure reasons are unchanged.
    `RecordWriter` (Create / Update) failures stay unreported; `JobInterruptedException` is never
    reported.

## Non-goals

- Spec 58: fakes on laravel/ai's `Agent::fake()` / `Image::fake()` / `Transcription::fake()`; native
  `AiGenerator::fake()`; removing fake branches from production code (`ProcessChunkJob`, the action);
  the merged fake plumbing; the shared AI-call helper.
- Spec 39: `refine()` through `AiGenerator`; continuing conversations via `RemembersConversations`.
- Later: `BatchRunConfig` sub-objects (41 §4.6); Filament `^5.12` + dropping `FilamentCompat`;
  `HasProviderOptions`; documenting worst-case retry attempts (ours × laravel/ai inner retry ×
  failover providers).

## Testing

- Each bug: a test that fails first.
- Single-call tests move to the `RowResult[]` payload; fake tests adapted.
- Existing tests may be edited only where this spec changes behaviour (removed BC tests, payload,
  validation messages, duplicates).
- `vendor/bin/pest`, `vendor/bin/pest --parallel`, `composer analyse`, `vendor/bin/pint --test` green.

## Docs

- `documentation/ai-generate-action.md` (single-call handler payload, preview rejection),
  `documentation/ai-generator.md`, `documentation/configuration.md` (`locale.default` removed, results
  migration standard), CHANGELOG *Unreleased* (Fixed / Removed / **Breaking**), `specs/status.md`.

## Deviations / implementation notes

- **Item 1, contract change.** The storage settings reach the factory through new trailing
  parameters on `ComponentFactory::toFormValueFromFile(..., ?string $disk = null, ?string $directory = null,
  ?string $visibility = null)` (base, `TextFactory`, `FileUploadFactory`). Custom factories implementing
  the method must add them (breaking, in the CHANGELOG). `TextFactory` falls back to the config;
  `FileUploadFactory` ignores them (Livewire temp upload, the component's disk applies on save), so the
  settings stay ignored for `FileUpload` targets, as documented.
- **Item 4, `withTools`.** `SolarisAgent::withTools()` and its `$tools` property are gone; `tools()`
  returns `[]` and per-call tools go through laravel/ai's runtime tools. Refinement and the first call
  share `HasPromptPipeline::resolvePipelineTools()`.
- **Item 5, `invocationId` availability.** `SolarisResponseReceived` gained a trailing
  `?string $invocationId = null`. It is set for agent calls only (`AgentResponse::$invocationId`); image and
  transcription responses have none, and on failure it is generated inside laravel/ai's `prompt()` and not
  reachable, so `SolarisResponseFailed` has no `invocationId` and keeps the requested provider/model.
  The Solaris fakes still report requested values and a null id.
- **Item 10, single-call semantics.** `forModel()` + handler without a source runs as a from-scratch batch
  run (`Handle::bulk`), so beyond the payload (`RowResult[]`, `$data` kept as an alias of `$rows`) it takes
  batch semantics: the batch completion notification is sent (kept on purpose, opt out with
  `->onCompletion([])`), a throwing handler fails the rows instead of `report()` + `handler_error`, output is
  sanitized, retries / `collectResults()` / `completionMessage()` apply, `count()` must be ≥ 1, zero
  generated rows means no handler call, and the AI's `failed[]` entries go to the summary, not the handler.
  A class handler must be a `ChunkHandler`. `->queued()` stays rejected for any handler without a source,
  even a `ChunkHandler` class (possible follow-up); a closure-gated `->queued(fn () => …)` is ignored on
  such a call, which runs inline (as before spec 57; the custom-schema single call likewise). A custom `outputSchema()` single call is unchanged:
  raw, unsanitized array, `report()` + `handler_error` on a throw.
- **Item 11, exception class.** The three rules now raised by `AiGenerator::validateRun()`
  (`outputSchema()` + `forModel()`, write terminal without `forModel()`, `updateRecords()` without a source)
  throw `InvalidArgumentException` instead of `RuntimeException`, not only with new messages. To make them
  reachable on every path, `baseGenerator()` passes both schema sources on, the action routes a write
  terminal without `forModel()` to the from-scratch path instead of the single call, and
  `resolveFromScratchDestination()` returns `Update` for `updateRecords()`.
- **Item 11, kept rule.** "requires a schema source" (`RuntimeException`) stays on the action: without it
  the custom-schema single call would make an unstructured call.
- **Known limitation, queued tools.** Queued runs do not carry `AiGenerator::tools()` to the worker
  (`BatchRunConfig` / `ProcessChunkJob` never did). Not a regression; documented in `ai-generator.md`,
  backlog entry in `status.md` (later spec).
