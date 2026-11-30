# 54 — Queue plumbing: queue choice, throttling, upgrade-safe jobs

> **Status:** Implemented (2026-11-30), branch `feature/queue-plumbing`, not merged.
>
> **Deviations from the design:**
> 1. The writing marker key uses a construction-time UUID (`solaris:job:{markerId}:writing`) rather than the queue job uuid.
> 2. A second cache marker `solaris:job:{markerId}:recorded` prevents a finished job's rows being recorded twice by `failed()` (Laravel calls `failed()` on a fresh unserialized instance, so an in-memory flag cannot work).
> 3. The `SolarisBatchProgressed` dispatch is wrapped so a listener error cannot fail a finished job.
> 4. The retry window is per run: `max(throttle_window, ceil(jobs / perMinute) + 60)` minutes, computed at dispatch and carried in `BatchRunConfig::$throttleWindowMinutes` (null → config); it also sets the marker TTLs. A throttled run's jobs get initial delays (job *i* waits `intdiv(i, perMinute)` minutes, capped at 15 minutes — SQS rejects a `DelaySeconds` above 900) to cut release churn.
> 5. A job that throws inside `handle()` records its rows as failed (`job failed: …`) and sets the recorded marker **before rethrowing**, because Laravel's batch bookkeeping (which may run `FinalizeRun`) runs before `failed()`. `failed()` dedups via the marker; failures only the worker decides on (window exceeded, hard crash) can still land after finalisation.
> 6. The sync skip checks the job instance (`$this->job instanceof SyncJob`) instead of the driver name, covering `sync`, `deferred`, `background` and `failover`-to-sync.
>
> **Date:** 2026-11-30.
> **Context:** Fifth implementation spec of roadmap step 1 in [`status.md`](status.md), after
> [53](53-one-call-per-row.md). Implements [41](41-handler-terminal-and-agent-reuse.md) §4.2 (queue
> targeting + optional throttle) and the queue items parked by the reviews of specs 51–53.
> **Renumbering (Sten, 2026-11-30):** the old "spec 54" was split — this spec is the queue
> plumbing; **55** = retries (`Handle::…->tries()->backoff()`); **56** = `->collectResults()` +
> `->completionMessage()`. Release 0.5 after 56.

---

## Why

Every queued Solaris job lands on the app's default queue and connection. One drop of twenty
invoices — now twenty jobs (spec 53) — starves every other job in the application, and there is no
way to stay under a provider's rate limit. A smaller defect rides along: queued jobs serialised
before an upgrade crash after it (new fields read uninitialised).

## Decisions

1. **Queue and connection are choosable** per run, per action, and as config / panel-plugin
   defaults ([41](41-handler-terminal-and-agent-reuse.md) §4.2).
2. **Throttle = a shared rate limit** across all throttled Solaris runs, keyed `solaris` by default,
   with an optional custom key (`->throttle(10, key: 'openai')`) — provider limits are per API key,
   not per run (Sten, 2026-11-30, option b). Off by default.
3. **Retries are not in this spec** (spec 55). Recorded for 55 (Sten, 2026-11-30): a retry retries
   the failed step **in place** — the AI call again, or the handler again for that row only — with
   the backoff waited in between, inline and queued alike; no job-level re-run, nothing counted twice.
4. **Re-run safety (Sten, 2026-11-30):** a throttled job may run again after a crash/timeout as long
   as it had not yet started writing — the AI call itself has no side effects. It sets a "writing
   started" marker just before its first write/handler call; a job that reappears with the marker set
   fails instead of re-running.
5. **Run-level files stay in each job** (Sten, 2026-11-30, option a): no once-per-run storage — it
   would keep uploaded files in the database and decode them on every run read. Documented instead:
   use disk-backed files for large queued runs (a disk-backed file is just a path).
6. **Future improvement (Sten, 2026-11-30):** honour the provider's retry / rate-limit HTTP headers
   (e.g. `Retry-After`) — natural fit for spec 55's backoff. Not built here.

## API

```php
AiGenerator::make()
    // ...
    ->runQueued(Queued::on('ai')->connection('redis')->throttle(10));          // 10 jobs/minute, key 'solaris'

->runQueued(Queued::make()->throttle(30, key: 'openai'));
```

| Object | Method | Notes |
|---|---|---|
| `Queued` | `static on(string $queue): self` | `make()` + `->queue($queue)` |
| | `->queue(string $queue)`, `->connection(string $connection)` | override the defaults below |
| | `->throttle(int $perMinute, string $key = 'solaris')` | `$perMinute >= 1` else `InvalidArgumentException('AiGenerator: Queued::throttle() needs at least 1 job per minute.')` |
| config | `batch_tracking.queue.name` / `batch_tracking.queue.connection` (default `null` = the app's default) | `FilamentSolarisConfig` getters |
| `FilamentSolarisPlugin` | `->queue(?string $name)`, `->queueConnection(?string $connection)` | per-panel defaults, like the other `default*` setters |
| `AiGenerateAction` | `->queue(string\|Closure $queue)`, `->queueConnection(string\|Closure $connection)`, `->throttle(int\|Closure $perMinute, string $key = 'solaris')` | evaluated at execution with `$userInput`; only meaningful with `->queued()` — set without it → ignored, no error *(my call: mirrors how `->tracked()` is ignored on queued runs)* |

**Resolution order** for queue / connection: run option (`Queued`) → action setter → panel plugin →
config → the app's default. Resolved **in-request at dispatch** and carried in the job, so the worker
never needs the panel.

## Behaviour

### Queue and connection
- Applied to every `ProcessChunkJob` of the run **and** to `FinalizeRun` (the `Bus::batch` gets
  `->onQueue()` / `->onConnection()`; `FinalizeRun` is dispatched on the same queue/connection).
- Inline runs ignore them.

### Throttle
- Implemented with Laravel's `RateLimited` job middleware on `ProcessChunkJob`, using a limiter the
  package registers in `FilamentSolarisServiceProvider` (name: `solaris`), resolving
  `Limit::perMinute($job->throttle['perMinute'])->by($job->throttle['key'])`. Jobs without a throttle
  get no middleware.
- **Attempts:** a throttled job is released **before doing any work**; Laravel counts a release as an
  attempt. A throttled job therefore uses `retryUntil()` (now + a window; default 24 hours, config
  `batch_tracking.queue.throttle_window` in minutes) and `$maxExceptions = 1`, so a real exception
  still fails it on the first one, exactly as today. Un-throttled jobs keep `$tries = 1`.
- **Re-run guard (decision 4):** a timeout or any other exception fails a throttled job immediately
  (`maxExceptions = 1`); only a hard crash (OOM / SIGKILL) can make it be picked up again inside the
  window. That is safe up to and including the AI call. Just before its first write / handler call the job
  sets a "writing started" marker (`Cache::add('solaris:job:{job uuid}:writing', true, $window)`);
  a job that starts with the marker already set fails immediately
  (`RuntimeException('Solaris job interrupted after writing started; not re-run to avoid duplicate writes.')`).
  Rows written just before such a crash exist but are counted as failed (documented edge case).
  Applies only to throttled jobs (un-throttled jobs are never re-run).
- **Sync connection:** the throttle is **skipped** when the job runs as a `SyncJob` (`sync`,
  `deferred`, `background`, `failover` falling back to sync; `RateLimited` releasing a `SyncJob` would
  silently drop it). *(My call, from the builder check.)*
- **Shared key, different limits:** each job checks its own `perMinute`; runs sharing a key should use
  the same value (documented). *(My call.)*
- `FinalizeRun` is not throttled.

### Job-level failures are recorded per row
- `ProcessChunkJob` gains a `failed(Throwable $e)` hook: when a job fails as a whole (throttle window
  exceeded, the re-run guard, a crash on its last attempt), its rows are recorded on the run as failed
  rows (`job failed: <message>`, identifiers as the job would have used — run-wide positions in
  per-row / Handle runs, chunk-local `_index` / PK otherwise) through `DatabaseBatchSink`, so they
  appear in the failure report and `succeeded + failed + discarded` still adds up. Rows the job had
  already recorded are not recorded twice (the outcome is only recorded at the end of the job, so a
  job that fails never recorded any). *(My call, from the builder check.)*

### Upgrade-safe queued jobs
- `BatchRunConfig` (readonly, promoted properties) and `ProcessChunkJob` gain `__unserialize()`
  that fills **defaults for every field added since 0.4.1** when the serialised payload lacks them
  (spec 51 hooks, spec 52 handler/schema/userInput, spec 53 onePerCall/chunkOffset/rowAttachments,
  and this spec's fields), so a job queued before an upgrade still runs after it.
  `ProcessChunkJob` uses `SerializesModels`, whose `__unserialize` must keep working (call it, then
  fill defaults).
- Test: unserialise a payload built without the new fields → the job/config reads the defaults.

### Run-level attachments
- Unchanged: still serialised into each job (decision 5). Docs: prefer disk-backed run-level files
  on large queued runs.

## Testing

- `Queued::on()`/`->queue()`/`->connection()`/`->throttle()` reach the dispatched batch and every job
  (`Bus::fake` / `Bus::assertBatched`: `queue`, `connection` on the batch and jobs; `FinalizeRun` on the
  same queue); resolution order (run option > action > plugin > config > null).
- Throttle: job has the `RateLimited` middleware with the limiter name and key; un-throttled job has
  none and `$tries = 1`; throttled job has `retryUntil()` and `$maxExceptions = 1`;
  `throttle(0)` throws; the registered limiter returns `perMinute` by key.
- Action: `->queue()` / `->queueConnection()` / `->throttle()` (static and Closure with `$userInput`)
  reach the job; ignored on inline runs.
- Upgrade safety: an old-shape serialised `BatchRunConfig` and `ProcessChunkJob` unserialise with
  defaults and the job runs (sync).
- Re-run guard: a throttled job whose marker is set fails with the message and records its rows;
  a throttled job re-run before the marker (crash during the AI call) processes normally.
- Sync connection: a throttle on `sync` adds no middleware.
- `failed()` hook: rows recorded as `job failed: …`, counts add up, failure report contains them.
- Existing queued tests pass unedited.

## Docs

- `documentation/ai-generator.md` (queued section) and `documentation/ai-generate-action.md`:
  queue / connection / throttle, the shared-key semantics, `retryUntil` note.
- `documentation/configuration.md` (or wherever config keys are documented) + the panel plugin docs:
  the new config keys and setters.
- CHANGELOG *Unreleased*: Added (queue options, throttle), Fixed (upgrade-safe jobs; job-level
  failures now recorded per row).
- `specs/status.md`: renumbering (54 queue plumbing, 55 retries, 56 results + completion message,
  release 0.5 after 56), progress, the future-improvement note (provider retry headers).

## Non-goals

- Retries / backoff / idempotency (spec 55); `collectResults()` / `completionMessage()` (spec 56).
- Honouring provider `Retry-After` headers (future).
- Concurrency limits (max jobs in flight) — rate limit only.
- Storing run-level files once per run (decision 5).

## Left to the builder

0. Which marker store (default cache store) and key shape, as long as it is per job attempt-proof.
1. Exact `__unserialize()` mechanics for the readonly `BatchRunConfig` and the job.
2. Where the throttle settings live on the job (a job property vs `BatchRunConfig`).
3. Config key names under `batch_tracking.queue` if they clash with existing structure.
