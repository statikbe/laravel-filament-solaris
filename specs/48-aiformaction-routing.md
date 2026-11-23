# 48 — Route `AiFormAction`'s AI call through `AiGenerator`

> **Status:** Implemented (2026-11-23).
> **Deviations from the design:**
> - `createAgent()` was removed along with `runFakePipeline()`; `configureAgent()`, `applyGenerationOptions()` and `resolveAiCallParams()` stay because `refine()` still uses them.
> - Under the fake, the `warnIfSourceFieldsEmpty()` guard is still skipped (three existing tests rely on it).
> - Under the fake, tools closures are evaluated and prompt logging runs.
> **Date:** 2026-11-23.
> **Context:** Step 2 of the combined order in [41](41-handler-terminal-and-agent-reuse.md) §7,
> after [42](42-field-metadata-and-selection.md) steps 1–4 ([44](44-per-field-selection.md),
> [45](45-field-metadata-core.md), [46](46-metadata-presets.md), [47](47-field-annotations.md)).
> Umbrella: [36](36-ai-generator-service.md). Prepares [39](39-conversational-preview-exploration.md).

---

## Goal

`AiFormAction`'s **first** AI call goes through `AiGenerator`, so the form action and headless
callers share one engine for the agent, events, prompt logging, tools, generation options and
provider defaults. `HasPromptPipeline::runPipeline()` stops building its own `SolarisAgent` —
the last split-brain in the engine (`status.md` Track A).

## Non-goals

- **`refine()` / `continue($conversationId)`** stays on its current path. Conversation
  continuation in the service belongs to spec 39.
- **The batch path** (`runBatch()`, `responseGenerator()`, queued runs) is untouched.
- **`runInline()` ignoring `forModel()` / `sanitize()`** without a write terminal (found in the
  spec 43 review) stays open; the form action sanitizes on its own side and does not hit it.
- No change to prompt building, value transformation, sanitizing, metadata unwrap, preview,
  selection, annotations or write-back. All of that stays in the action.

## Decisions

1. **Scope (b):** every first call is routed, conversational ones included, via a
   `->conversational()` flag on the generator. This avoids forking `runPipeline()` into two
   call paths. Only `refine()` stays behind. *(Sten, 2026-11-23.)*
2. **The fake (ii):** `AiFormActionFake` plugs into a single-call seam on the generator and
   replaces only the model call — the same shape as `AiGenerateAction`'s fake on
   `responseGenerator()`. `runFakePipeline()` and the fake branch in `AiFormAction::execute()`
   are deleted, so every form test runs the real routed path. *(Sten, 2026-11-23.)*
   Rejected: keeping the parallel fake pipeline (routed code untested by the form suite; keeps
   a duplicate of prompt/provider/event logic); building on laravel/ai's `SolarisAgent::fake()`
   (cannot record action-level call details, needs a wrapper anyway).
3. **One sensible approach:** the action builds a generator per call and calls `runInline()`,
   as `AiGenerateAction::buildGenerator()` already does. Rejected: a shared request object
   (a second layer for one caller); a "form mode" on the generator that knows factories and
   transforms values (pulls Filament concepts into a service spec 36 keeps Filament-free).

4. **`DictationFieldAction` is routed too.** It shares `HasPromptPipeline`: with a prompt
   builder, `processTranscript()` calls `runPipeline()` (or `runFakePipeline()` under
   `AiFormActionFake`). Because `runPipeline()` is routed in the trait, dictation's
   prompt-builder path is routed with it, and the fake closure lives in the **trait**, not in
   `AiFormAction`. `processTranscript()` loses its fake branch like `execute()` does. The
   dictation fake tests must stay green unchanged. *(My call, from the builder check.)*

### Correction to `status.md`

`status.md` lists "the form fake would be silently bypassed" as the blocking routing risk. That
was the wrong way round: the fake never touches `runPipeline()` — `execute()` diverts to
`runFakePipeline()` first (`AiFormAction.php:103`). Routing cannot bypass it; the actual
problem is that the form suite never exercises the code being routed. Decision 2 fixes that.

Also resolved: **no factory support is needed on the service.** `SolarisAgent::schema()`
(`src/Agents/SolarisAgent.php:157-161`) with factories and no resolver simply runs
`FactorySchema::resolver($factories)`. The action always passes a schema closure — spec 39's
open "factory-schema support on the service" question disappears.

## Design

### 1. `AiGenerator` additions

```php
public function conversational(bool $conversational = true): static
public function singleResponseGenerator(Closure $generator): static
// @param Closure(string $prompt, array<int, File> $attachments): array<string, mixed> $generator
```

- **`conversational()`** — the single call uses `ConversationalSolarisAgent` (which prepends
  the `_message` schema field) and, when a user is known (`forUser()` value, else
  `auth()->user()`), calls `->forUser($user)` on it so laravel/ai stores the conversation.
  With no user, `forUser()` is skipped and nothing throws — today's behaviour.
  `GenerationResult::$conversationId` already carries the id back.
  Combining `conversational()` with a write terminal (batch run) throws
  `InvalidArgumentException` at `runInline()` / `runQueued()` — no use for it yet.
- **`singleResponseGenerator()`** — internal seam, documented as the action fake's hook (like
  `responseGenerator()`). When set, `runSingleStructuredCall()` does **not** call
  `callAgent()`; it calls the closure with the rendered prompt and the attachments and builds
  the `GenerationResult` from the returned array. Exceptions from the closure propagate
  unchanged. Events are the closure's responsibility (the action's fake closure fires them —
  see §3), exactly as with the batch seam.
- **Synthetic response.** `GenerationResult::$response` stays non-null (no API change to a
  shipped 0.4 class): the seam path wraps the array in a synthetic
  `StructuredAgentResponse` (invocation id `fake-…`, the array as `structured`, its JSON as
  `text`, zero `Usage`, empty `Meta`). `usage` is that zero usage; `conversationId` is null
  unless the closure's caller sets it — see §3 for how the fake provides one.
- **Prompt logging moves into the single-call path:** the prompt log, `logAgentSchema()` (the
  configured agent) and `logResponse()` (data + conversation id) run inside
  `runSingleStructuredCall()`, for both the real call and the seam. Headless callers get them
  too. The action stops calling them. `SolarisPromptLogger::log(string $prompt, array
  $factories)` builds its `schema` entry from factories, which the generator does not have:
  add a resolver-based variant (`logPrompt(string $prompt, ?Closure $schemaResolver)`, same log
  line, schema built by running the resolver) and have `log()` delegate to it via
  `FactorySchema::resolver($factories)`. *(My call.)*

### 2. `AiFormAction` / `HasPromptPipeline`

`runPipeline()` becomes:

1. Build the prompt and factories as today (`buildPrompt()`).
2. Build a generator: `->prompt($prompt)`, `->schema(...)` (`FactorySchema::resolver($factories)`,
   or `$metadata->wrap(FactorySchema::resolver($factories))` when field metadata is on — what
   `configureAgent()` does today), provider + model, timeout and options (the action's resolved
   values, as `resolveAiCallParams()` / `resolveGenerationOptions()` produce them), attachments
   (`resolveAttachments($userInput)`), evaluated tools, `eventSource($this->getName(),
   static::class)`, `forLivewire($this->getLivewire())`, `forUser(auth()->user())`, and
   `conversational()` when `isConversational()`.
   The action passes **its own resolved** provider, model and timeout explicitly (the values
   `resolveProviderAndModel()` / `resolveTimeout()` give today), so the generator's own
   config-default fallbacks do not change which provider or model a form action uses.
3. `runInline()`; on success pass `$result->data` and `$result->conversationId` into the existing
   `applyResults()`.
4. On `AiException`: when the fake is active, send a danger notification titled with the
   exception message and do **not** `report()` it (today's fake behaviour); otherwise
   `SolarisNotification::sendAiErrorNotification($e)` (real-path behaviour unchanged). Return
   either way. The generator, or the fake closure, has already fired `SolarisResponseFailed`;
   the action must not fire it again. *(My call: switching on `AiFormActionFake::isActive()`
   in the catch keeps both paths' notifications exactly as today without a fake-only exception
   class.)*
   Non-`AiException` throwables: the generator's `callAgent()` already wraps every `Throwable`
   into `AiException`, matching `executeAiCall()`'s behaviour.

`createAgent()`, `configureAgent()` and `applyGenerationOptions()` remain only if `refine()`
still needs them; otherwise they go.

### 3. The fake

When `AiFormActionFake::isActive()`, `runPipeline()` (in `HasPromptPipeline`, so it serves
`AiFormAction` and `DictationFieldAction` alike) sets `singleResponseGenerator()` to a closure
that captures the action's resolved provider, model, timeout and options and, in this order:

1. records the call with `recordCall($this->getName(), $sourceData, $prompt, $provider, $model,
   $timeout, $options, $attachments)` — the same arguments as today, so every `assertCalled*`
   assertion keeps working;
2. for a simulated **error**: fires the fake failure event (`dispatchFakeResponseFailed`) and
   throws `AiException` with the fake's message;
3. for a simulated **timeout**: same, with `filament_solaris_trans('notifications.timeout')`;
4. otherwise fires the fake success event (`dispatchFakeResponseReceived`) and returns
   `$fake->resolve($this->getName()) ?? []`.

Conversational runs under the fake still yield `'fake-conversation-id'`: the action
substitutes it when `isConversational()` and the result carries no id (the seam returns no
id). `runFakePipeline()` and the `AiFormActionFake::isActive()` branch in `execute()` are
deleted; `execute()` keeps its `warnIfSourceFieldsEmpty()` guard for both paths *(builder:
check whether any fake test relies on skipping that guard; if so, keep the current order for
the fake and note it)*.

**Notifications must not change.** Today the fake shows the fake's message for an error and
the timeout string for a timeout, without reporting the exception. After routing both arrive
through the catch in §2.4, whose fake branch keeps exactly that. Because the seam skips
`callAgent()`, the failure event fires once — from the closure — and is never wrapped again.

## Acceptance

- The whole existing suite passes **unchanged** — in particular every `AiFormAction` fake
  test, including error/timeout notification texts and conversational tests. Any test that has
  to change is called out in the implementation report with the reason.
- New `AiGenerator` tests: `conversational()` uses `ConversationalSolarisAgent`, adds
  `_message`, returns the conversation id, attaches the user; `conversational()` + a write
  terminal throws; `singleResponseGenerator()` skips the agent, receives prompt + attachments,
  propagates exceptions, yields a `GenerationResult` with the data; prompt logging fires on
  the single-call path.
- One feature test runs an `AiFormAction` against laravel/ai's `SolarisAgent::fake()` (not
  `AiFormActionFake`) and asserts the form is filled — the real routed path end to end.
- `SolarisResponseReceived` / `SolarisResponseFailed` fire exactly once per run on the real
  path and under the fake.
- PHPStan level 5 clean, Pint clean.

## Left to the builder

1. Whether `createAgent()` / `configureAgent()` / `applyGenerationOptions()` survive (only
   if `refine()` uses them).
2. Building the synthetic `StructuredAgentResponse` (`Meta` constructor arguments).
3. The `warnIfSourceFieldsEmpty()` order under the fake (§3).

## Docs

- `documentation/ai-generator.md`: `conversational()` and that the single call now logs
  prompts. `singleResponseGenerator()` stays undocumented (internal seam), like
  `responseGenerator()`.
- `specs/status.md`: the routing row → this spec; strike the "form fake would be silently
  bypassed" and "service cannot accept factories" gaps with a pointer here.
- CHANGELOG *Unreleased*.
