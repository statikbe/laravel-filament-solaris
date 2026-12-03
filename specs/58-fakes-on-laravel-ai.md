# 58 — Fakes on laravel/ai's fakes

> **Status:** Design approved (2026-12-03), not implemented.
>
> **Date:** 2026-12-03.
> **Context:** After [57](57-cleanup.md). From the laravel/ai reuse audit (installed v1.4.2). Next:
> [39](39-conversational-preview-exploration.md) (refine via `AiGenerator`, `RemembersConversations`).

---

## Why

The package's fakes are ~1,150 lines of static singletons, checked from production code in 64
places across 8 classes (including `ProcessChunkJob`). A faked test therefore skips the real code
(prompt building, retries, events, sanitizing); a headless queued `AiGenerator` run is faked by
the *action's* fake; and a call from an action that isn't faked makes a real API call. laravel/ai
1.4 fakes at the provider level — `Agent::fake()`, `Image::fake()`, `Transcription::fake()` — with
`assertPrompted` and `preventStrayPrompts()`.

## Decisions (Sten, 2026-12-03)

1. **Our test API stays** (option a): each fake is rebuilt on laravel/ai's fakes; app tests never
   need to know our agent classes (`SolarisAgent`, `ConversationalSolarisAgent`).
2. **Each fake catches only its own action** (as today). A call from an action (or generator) that
   isn't faked throws — never a real call.
3. **Stray-call protection:** laravel/ai's `preventStrayPrompts()` is on whenever any Solaris fake
   is active.
4. `fakeTimeout()` and `fakePartial()` stay.
5. **Removed:** the undocumented `AiGenerator` seams `->responseGenerator()`,
   `->singleResponseGenerator()`, `->rowResponseGenerator()` (they existed only to plug fakes in).

## Test API

- **Unchanged:** `AiFormAction::fake()` / `fakeError()` / `fakeTimeout()` / `fakePartial()` /
  `fakeRefinement()`; `AiGenerateAction::fake()` / `fakeEach()` (entries may be a `Throwable`);
  `ImageGenerationAction::fake()`; `DictationFieldAction::fake()`, `DictationToolbarAction::fake()`.
  Existing assertions keep their names and meaning.
- **New:**
  - `AiGenerator::fake()` / `fakeEach()` / `fakeError()` for headless runs (inline and sync queue).
  - `assertPrompted(Closure(AgentPrompt): bool)` on every text fake, scoped to that fake's own calls.
  - `ImageGenerationAction::assertGenerated(...)` on top of laravel/ai's image fake.
  - A `WithImageGenerationActionFake` reset trait.
- Errors, timeouts and `Throwable` entries become a fake reply that **throws**, so the real retry,
  failover, error-notification and failure-report code runs.

## Under the hood

1. Each `SolarisAgent` / `ConversationalSolarisAgent` carries the class that started the call (the
   action class, or `AiGenerator` for headless runs). The queued worker sets it from
   `BatchRunConfig::actionClass`.
2. One shared laravel/ai fake per agent class (`FakeRouter`) sends each call to the fake of the
   class that started it, and throws `"No Solaris fake for <class>"` when there is none. Both agent
   classes are always faked together.
3. Image generation goes through `Image::fake()` (the fake's stored path kept); transcription
   through `Transcription::fake()`; dictation's optional AI cleanup through the text fake.
4. All `…Fake::isActive()` / `getInstance()` checks are removed from `src/` outside `src/Testing`;
   action and generator code no longer knows whether it is faked.
5. `AgentCaller` and `SolarisAction::executeAiCall()` become one shared AI-call helper (timing,
   `SolarisResponse*` events, error wrapping) used by every call path.
6. One shared fake base (activation, reset, call recording, shared assertions). The `With…Fake`
   traits stay.

**Limitation (documented):** fakes live in the test process — they cover inline runs, the `sync`
queue and `Queue::fake()`, not a separately running worker (same as laravel/ai).

## Testing

- Our suite moves to the new fakes; the files using the removed seams switch to
  `AiGenerator::fake()`. App-facing fake behaviour stays the same.
- New: a call from an un-faked action throws; two faked actions in one test each get their own
  response; a faked run passes through the real code (retries, events, sanitizing); a headless
  queued run is faked by `AiGenerator::fake()`, not by the action's fake; with no fake active, no
  Solaris code path reads fake state.
- `vendor/bin/pest`, `vendor/bin/pest --parallel`, `composer analyse`, `vendor/bin/pint --test` green.

## Docs

- `documentation/testing.md` rewritten: per-action fakes, `AiGenerator::fake()`, `assertPrompted`,
  stray-call protection, the queue limitation.
- CHANGELOG *Unreleased* **Breaking**: removed seams; an un-faked call throws while any fake is
  active.

## Non-goals

- Spec 39 (conversational / preview).
- Rewriting app tests beyond the removed seams.
