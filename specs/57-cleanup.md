# 57 — Cleanup: bugs, compatibility scaffolding, thin `AiGenerateAction`

> **Status:** Design approved (2026-12-02), not implemented.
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
