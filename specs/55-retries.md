# 55 — Retries: AI calls and handlers, retried in place

> **Status:** Implemented (2026-12-01), branch `feature/retries`, not merged.
>
> **Deviations from the design:**
> 1. Worker usage events were added in this spec (Sten, 2026-12-01): the queued worker now dispatches `SolarisResponseReceived` / `SolarisResponseFailed`.
> 2. `retryWhen` accepts `class-string<RetryDecider>|Closure`; a Closure is rejected on `runQueued()`.
> 3. An `InsufficientCreditsException` anywhere in the exception chain vetoes an AI-call retry.
> 4. The inline fake seam dispatches `SolarisResponseFailed` for `Throwable` entries; the worker's fake branch dispatches no events.
>
> **Date:** 2026-11-30.
> **Context:** Sixth implementation spec of roadmap step 1 in [`status.md`](status.md), after
> [54](54-queue-plumbing.md). Implements the retry half of [41](41-handler-terminal-and-agent-reuse.md)
> §3.1 / §6.4 (renumbered from the old "spec 53/54"). Next: 56 (`->collectResults()` +
> `->completionMessage()`), then release 0.5.

---

## Why

Transient LLM failures (rate limits, overloaded providers, dropped connections) are common, and a
long run of invoices should not lose rows to them. Handlers (`Handle::using()`) call app code that
may hit its own transient failures. Today every failure is final: the AI call or the handler fails
once and the row is recorded failed.

## Decisions (Sten, 2026-11-30)

1. **Retry the failed step in place** (from spec 54): the AI call again, or the handler again for
   that row (or chunk, for `Handle::bulk`), waiting the backoff in between — inline and queued
   alike. No job-level re-run; nothing counted twice. A job therefore still fails only after its
   own attempts are exhausted, so spec 54's "record the job's rows on a job-level failure" stays
   correct.
2. **Settings split by step** (option b):
   - **AI-call retries** are a run setting — `Inline` / `Queued` `->retries(...)` and the action's
     `->retries(...)` — and apply to **every destination** (`Create`, `Update`, `Handle`): when the
     AI call fails nothing has been written, so retrying it is safe.
   - **Handler retries** live on the destination — `Handle::using(...)->tries(...)` — because they
     re-run the app's own code.
   - Write destinations (`Create` / `Update`) keep a single write attempt
     ([41](41-handler-terminal-and-agent-reuse.md) §6.4).
3. **Which AI errors are retried — the same rule as laravel/ai:** an error that implements
   `Laravel\Ai\Exceptions\FailoverableException` (rate limited, overloaded, connection) is retried;
   `InsufficientCreditsException` is **not** — laravel/ai fails over to the next provider on it but
   its own retry skips it (`HandlesFailoverErrors::retryAfterSeconds()`), and Solaris does the same.
   Anything else (e.g. `InvalidApiKeyException`, a schema / parsing error) fails at once.
4. **Handler opt-out uses the same marker-interface pattern:** a handler exception implementing
   `Statikbe\FilamentSolaris\Contracts\NotRetryable` (`interface NotRetryable extends Throwable {}`)
   fails the row immediately, without retries. `->retryWhen(Closure(Throwable): bool)` overrides the
   default decision.
5. **Provider `Retry-After` is honoured now** (the spec 54 future improvement): the wait before a
   retry is `max(backoff for this attempt, the provider's Retry-After)`, capped.

## How it fits with laravel/ai

laravel/ai already (a) retries a 429 / overloaded response once at the HTTP level when its
`Retry-After` is ≤ 10 seconds, and (b) fails over across configured providers
(`->provider([Lab::OpenAI, Lab::Anthropic])`) on any `FailoverableException`. Solaris's AI-call
retries wrap the **whole** call — they run after every configured provider has failed — so the
layers compose: provider failover first, then Solaris's retry with backoff.

## API

```php
AiGenerator::make()
    // ...
    ->resultsTo(Handle::using(CreateProposal::class)
        ->tries(3)                                   // handler: 1 + 2 retries
        ->backoff([10, 60])                          // seconds before retry 1, 2
        ->retryWhen(SkipValidationErrors::class))      // optional; a Closure works inline only
    ->runQueued(Queued::on('ai')->retries(3, backoff: [5, 30, 120]));            // AI calls
```

| Where | Method | Notes |
|---|---|---|
| `Inline`, `Queued` | `->retries(int $times, int\|array $backoff = [5, 30, 120])` | `$times` = number of **retries** after the first attempt (≥ 0; `retries(0)` = off, the default); `$backoff` seconds — an int for every retry, or a list per retry (the last value repeats) |
| `Handle` | `->tries(int $tries)` | total attempts per row (per chunk for `bulk`), ≥ 1, default 1 |
| | `->backoff(int\|array $seconds)` | as above; default `[5, 30, 120]` |
| | `->retryWhen(class-string<RetryDecider>\|Closure(Throwable): bool $decide)` | replaces the default rule (retry unless `NotRetryable`); a Closure is rejected on `runQueued()` like other closures (same message pattern as spec 52's closure handler) — use a class implementing `Contracts\RetryDecider` (`public function shouldRetry(Throwable $e): bool`) *(my call, from the builder check: the established class-string\|Closure pattern)* |
| `AiGenerateAction` | `->retries(int\|Closure $times, int\|array $backoff = [5, 30, 120])` | AI-call retries for the action's run (inline and queued), evaluated with `$userInput` |
| | `->handlerTries(int $tries)`, `->handlerBackoff(int\|array $seconds)` | forwarded to the `Handle` the action builds (per-row / per-chunk handler runs only) |
| `Contracts` | `interface NotRetryable extends Throwable {}`, `interface RetryDecider { public function shouldRetry(Throwable $e): bool; }` | |
| config | `batch_tracking.retries.max_wait` (seconds, default 60) | cap on any single wait, incl. a provider's `Retry-After` |

Validation (`InvalidArgumentException`): `retries(<0)`, `tries(<1)`, a negative backoff value →
`'AiGenerator: …'` messages (wording: builder's call). `->handlerTries()` / `->handlerBackoff()` on
an action without a per-row / per-chunk handler → ignored, documented *(my call: mirrors the queue
options being ignored inline)*.

## Behaviour

### AI-call retries
- Applies to every AI call of a batch run: a batched chunk call (all its rows), a one-call-per-row
  call, and the from-scratch call — inline and on the worker.
- On a failure: if the error is retryable (decision 3) and attempts remain, wait, then call again
  with the same prompt and files. Otherwise the failure is final and handled exactly as today
  (batched: the chunk's rows fail; per-row: `AI call error: …`).
- **Wait** = `max(backoff[attempt], retryAfter)`, capped at `max_wait`. `retryAfter` is read from the
  `Retry-After` header of the HTTP response the exception wraps (`RateLimitedException` /
  `ProviderOverloadedException` → previous `RequestException` → `response->header('Retry-After')`,
  seconds or an HTTP date); absent or unparsable → ignored.
- The failure reason of a row whose call failed after retries keeps today's text (the last error's
  message); the attempt count is not added to it *(my call: reasons stay comparable across runs)*.
- **Events:** `SolarisResponseFailed` is dispatched for **every** failed attempt and
  `SolarisResponseReceived` once for the successful one — inline (as today, `AiGenerator::callAgent()`)
  **and now on the queued worker too** (Sten, 2026-12-01: no app relies on the worker being silent).
  On the worker: `actionName` / `actionClass` from the run config (`BatchRunConfig` gains a trailing
  `?string $actionClass` — the generator's source class), `user` resolved from the run row
  (`SolarisBatchRun::getUser()`, `null` when none), `livewireComponent` `null`; prompt usage logging
  (`SolarisPromptLogger::logUsage`) as inline. Ideally one shared call-and-dispatch helper serves both
  paths.
- The spec 54 "writing started" marker is still set only after a **successful** response — a retried
  call never sets it early.

### Handler retries
- Per row (`Handle::using`): the handler is called again with the **same** `RowResult` (same `key`
  — the idempotency key is stable across attempts by construction). Per chunk (`Handle::bulk`): the
  whole chunk call is repeated with the same `RowResult`s.
- Retry unless the exception implements `NotRetryable`, or `retryWhen` says no. After the last
  attempt the row (or chunk) fails with today's `handler error: <message>`.
- Wait = `backoff[attempt]`, capped at `max_wait` (no `Retry-After` — it is app code).
- The handler's own side effects are the app's responsibility; the docs point at `$result->key`.

### Waiting
- Implemented as a sleep **inside** the step (`Sleep::for(...)->seconds()` so tests can fake it),
  inline and on the worker. Docs: on the queue, the worker's / job's timeout must cover the worst
  case (`attempts × max_wait` plus call time); inline, retries extend the request — keep inline
  retries small.
- A throttled job (spec 54) counts against the rate limit once per job, not per retry — documented
  (the provider's `Retry-After` is the safety net).

### Testing support (the fake)
- Retries wrap the fake and the internal response seams too, so apps can test their retry setup.
  `AiGenerateActionFake::fakeEach()` accepts a `Throwable` as an entry: it is **thrown** for that call
  instead of returning a response (e.g. `fakeEach([new RateLimitedException(...), ['records' => …]])`
  → first call rate-limited, retried, second succeeds). Documented in `documentation/testing.md`.
  *(My call, from the builder check: without it the retry setup is untestable through the fake.)*
- Waits use `Sleep`, so tests call `Sleep::fake()` and assert the waited seconds.

## Internals (guidance)

- A small retry helper (e.g. `Support\Retry\RetryPolicy` with `times`, `backoff`, `decide`, and a
  `run(Closure $attempt): mixed`) used by both the AI-call path and `HandlerTerminal`.
- AI calls: the generator's and the worker's AI-call closures are wrapped; the retry decision needs
  the **original** laravel/ai exception (today it is re-wrapped as `BatchGenerationException` — keep
  the original as `previous` and inspect the chain).
- `BatchRunConfig` gains the AI-call retry settings (trailing, defaulted, `__unserialize`-safe as in
  spec 54); handler retry settings travel with the handler fields.
- Single calls (`runInline()` without a destination) and `AiFormAction` are **not** covered
  (non-goal).

## Testing

- Fake: a `Throwable` entry in `fakeEach()` is thrown for that call (inline and on the worker) and is
  retried when retryable.
- `retryWhen` with a class (resolved from the container on the worker) and a Closure (inline; rejected
  on `runQueued()`).
- Retry helper unit: attempts, backoff list / int / last-value repeat, cap, decide closure,
  `Sleep::fake()` assertions on the waited seconds.
- AI-call retries, inline and queued, for a batched chunk, a per-row call and a from-scratch call:
  a `RateLimitedException` then success → success, 2 calls, 1 wait; exhausted → today's failure;
  `InvalidApiKeyException` / `InsufficientCreditsException` → no retry; `Retry-After: 45` with
  backoff 5 → waits 45; `Retry-After: 600` → capped at `max_wait`; HTTP-date form parsed.
- Events: one `SolarisResponseFailed` per failed attempt and one `SolarisResponseReceived` on success —
  inline and on the worker (worker: action name/class from the config, user from the run, livewire
  null). CHANGELOG notes that queued runs now dispatch usage events.
- Handler retries: per row (same `RowResult` / `key` each attempt), per chunk, `NotRetryable` →
  no retry, `retryWhen` override, exhausted → `handler error:`.
- Action: `->retries()` (static and Closure with `$userInput`), `->handlerTries()` /
  `->handlerBackoff()` reach the run.
- Upgrade safety: old payloads unserialise with retries off.
- Existing tests pass unedited (retries default off).

## Docs

- `documentation/ai-generator.md`: "Retries" section — the two settings, which errors are retried
  (laravel/ai's rule), `Retry-After`, `NotRetryable` / `retryWhen`, waiting and timeouts, how it
  composes with provider failover, idempotency via `$result->key`.
- `documentation/ai-generate-action.md`: `->retries()`, `->handlerTries()`, `->handlerBackoff()`.
- `documentation/testing.md`: `Throwable` entries in `fakeEach()`; `Sleep::fake()` for waits.
- Config docs: `batch_tracking.retries.max_wait`.
- CHANGELOG *Unreleased*: Added. `specs/status.md`: progress; the spec 54 future-improvement line
  (provider `Retry-After`) marked done here.

## Non-goals

- Retries for single calls and `AiFormAction`.
- Retrying writes for `Create` / `Update`.
- Job-level re-runs (decision 1).
- `->collectResults()` / `->completionMessage()` (spec 56).

## Left to the builder

1. Retry helper name / location and the exact validation messages.
2. How the original exception is reached through the `BatchGenerationException` wrapping.
3. HTTP-date parsing details for `Retry-After`.
