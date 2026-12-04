# 58 — Fakes on laravel/ai's fakes

> **Status:** Implemented (2026-12-03), branch `feature/fakes`. See *Deviations / implementation notes* at the end.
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
   isn't faked never reaches a provider: the call throws `"No Solaris fake for <class>"`, which the
   action turns into its normal error notification, and the test **fails at teardown** with that
   message (via the `With…Fake` traits / `FakeRouter::reset()`). *(Wording updated 2026-12-04.)*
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

## Deviations / implementation notes

- **Call context instead of an agent property.** laravel/ai's fake reply closure gets the prompt, attachments,
  provider and model, not the agent, so "each agent carries the class that started the call" (Under the hood 1)
  became a call context: `Support\AiCallContext` holds the calling class and an `AiCallDescriptor` (name, user
  input, rows, source data, prompt, provider, model, timeout, options, refinement flag, image disk/directory)
  around the provider call only. Production sets it on every call, faked or not; the fakes read it. The worker
  sets it from `BatchRunConfig::actionClass`. `AiCaller::callerFor()` maps an event-source class that is a
  `SolarisAction` to that action, anything else to `AiGenerator`.
- **Shared helper.** `Support\Batch\AgentCaller` became `Support\AiCaller`, used by `SolarisAction::executeAiCall()`
  (new optional `$descriptor`), `AiGenerator` and `ProcessChunkJob`. `SolarisAction::dispatchResponseReceived()` /
  `dispatchResponseFailed()` and the `dispatchFake*` helpers were removed (one event path). A throwing usage
  listener on the action path is now reported and swallowed.
- **One registration per caller.** `FakeRouter::register()` routes a caller's text, image and transcription calls
  to the same `SolarisFake` (`reply()` / `replyToImage()` / `replyToTranscription()`), instead of separate
  registrations per kind.
- **laravel/ai internals.** The router reads the last recorded `AgentPrompt` (for a caller-scoped
  `assertPrompted()`) and un-installs its gateways through `Closure::bind` into `AiManager`'s protected state;
  laravel/ai has no getter or un-fake API. Every access is guarded with `property_exists` and throws a
  `LogicException` when laravel/ai renames them.
- **Mixing refused.** Activating a Solaris fake on top of an app's `SolarisAgent::fake()` /
  `ConversationalSolarisAgent::fake()` / `Image::fake()` / `Transcription::fake()` throws a `LogicException`;
  replacing one after activation adds a hint to the Solaris assertions' failure messages.
- **Router state** lives in the application container, like laravel/ai's fakes; `tests/TestCase.php` resets it in
  `tearDown()`. A test-setup mistake a fake noticed (an exhausted `fakeEach()` queue, a prompt-based dictation
  without `$aiResponse`) fails the test on reset (`SolarisFake::misuse()`), since the call itself fails through
  the real error path.
- **Handler assertions.** `assertHandledWith()` / `assertRowsHandled()` read handler calls through
  `Support\HandlerInvocations`, an unconditional no-op hook the router observes while a fake is active (a Laravel
  event would be swallowed by `Event::fake()`).
- **Dictation.** `Testing\FakeRecording` gives the dictation modal's upload a fake recording while a dictation fake
  is active (test-side `FileUpload::configureUsing()`), so the real transcription path runs. The AI call on the
  transcript is answered by `DictationFieldActionFake` itself (new `assertProcessedWith()`), not by an
  `AiFormAction` fake.
- **Image storage.** The image fake returns a 1×1 PNG that the real code stores (random filename), so
  `fake($storedPath)` lost its path and `getStoredPath()` was removed (Under the hood 3 kept the path). The fake
  fakes the action's disk when the test didn't (`Storage::fake()`), leaving a disk the test faked alone.
  `FileUploadFactory` now uses Livewire's `FileUploadConfiguration::storage()`.

Rulings during implementation (ledger):

- Keep the `Closure::bind` access to `AiManager`, guarded.
- Drop `dispatchResponseReceived()` / `dispatchResponseFailed()` rather than routing `AiCaller` through them.
- Fakes read a generic call descriptor set by production, instead of parsing the prompt text or production
  announcing calls to the fake.
- Fake errors (`fakeError()`, `fakeTimeout()`, `Throwable` entries) show the real generic error notification
  (provisional, for Sten to confirm).
- The public static test API (`Action::fake()` / `assert*()`) stays on the action classes; "no fake references in
  `src/`" applies to production paths.
- The empty-source-field check on `AiFormAction` runs under the fake (Sten may override).
- The image fake stores through the real storage path; `$storedPath` dropped (provisional, for Sten to confirm);
  the fake auto-fakes the action's disk.
- `DictationFieldAction`'s AI cleanup stays on its own fake (`assertProcessedWith()`); `fake()` keeps `''` as the
  default transcript (shows the real empty warning).

Deferred minors: `SolarisFake::failureMessage()` computes the hint eagerly; a non-array `records` entry makes
`BatchResponse::fromArray` crash the job instead of failing the chunk (pre-existing); `HandlerInvocations` could be
marked `@internal`; class-string row/chunk handlers run in-process are not recorded by `assertHandledWith()`.
