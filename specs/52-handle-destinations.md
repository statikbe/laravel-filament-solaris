# 52 — `Handle` destinations: results go to your code

> **Status:** Implemented (2026-11-30), branch `feature/handle-destinations`, not merged.
>
> **Date:** 2026-11-29.
> **Context:** Third implementation spec of roadmap step 1 in [`status.md`](status.md), after
> [50](50-generator-run-api.md) (run API) and [51](51-per-row-collection-and-after-written.md)
> (per-row collection + `afterWritten`). Builds the handler terminal decided in
> [41](41-handler-terminal-and-agent-reuse.md) §3.1 / §6.1–6.2. **Renumbering (2026-11-29):** the
> old "spec 52" was split — this spec is the handler destinations; one call per row + per-row
> attachments is now **spec 53**; the old 53 (retries, idempotency, `collectResults`, queue
> options, `completionMessage`) is now **spec 54**. Release 0.5 after 54.

---

## Why

The records loop only has write-back destinations (`Create` / `Update`). Half the real consumers
don't want write-back: Pacioli hands every result to its own `ProposalService`, which decides
what gets stored ([41](41-handler-terminal-and-agent-reuse.md) §2); a knxcou-style plausibility
check stores findings, not model attributes. `AiGenerateAction::handleUsing()` exists, but only as
one single call — combining it with `->sourceRecords()` or `->queued()` throws, and `AiGenerator`
has no handler destination at all. This spec makes the handler a real destination on the
records loop, headless and on the action, inline and queued.

## Decisions (Sten, 2026-11-29)

1. **Handlers work in both modes:** several rows per AI call (`perCall(n)`, reconciled by
   identifier, as today) and — in spec 53 — one call per row. This spec builds the batched mode
   and everything both modes share.
2. **A custom `->schema()` works in batched mode**: the `records[]` / `failed[]` envelope with the
   identifier field, today built only for `forModel()`, wraps any per-record schema.
3. **A throwing handler fails the row** (not a hook error). It is recorded like a write error —
   a `failure` problem row, counted in `failed`, in the failure report — and **not** `report()`-ed
   (handler failures are treated as expected data problems, same as write errors).
4. **Names:** `Handle::using()` (per row) / `Handle::bulk()` (per chunk) on the generator;
   `->handleUsing()` (per row when `->sourceRecords()` is set) / `->handleChunkUsing()` on the
   action.
5. **Split:** one call per row, per-row attachments and per-row queued jobs are spec 53.

Inherited from [41](41-handler-terminal-and-agent-reuse.md) §6: per-row payload is a dedicated DTO
(`RowResult`) with output, source, attachments, index and an idempotency key; no custom-DTO hook;
retries are spec 54 (write terminals stay `tries = 1`; this spec does not add `->tries()`).

## API

```php
// Headless, batched, per row
AiGenerator::make()
    ->prompt('Flag implausible values.')
    ->schema(fn (JsonSchemaTypeFactory $s) => [
        'plausible' => $s->boolean()->required(),
        'reason' => $s->string()->required(),
    ])
    ->inputRows(Rows::from($fields)->perCall(20)->context(['label', 'value']))
    ->resultsTo(Handle::using(StoreFinding::class))       // or a Closure (inline only)
    ->runQueued();

// Per chunk
->resultsTo(Handle::bulk(StoreFindings::class))          // receives array<int, RowResult>
```

| Object | Method | Notes |
|---|---|---|
| `Handle` | `Handle::using(class-string<RowHandler>\|Closure(RowResult): mixed $handler)` | once per row |
| | `Handle::bulk(class-string<ChunkHandler>\|Closure(array<int, RowResult>): mixed $handler)` | once per AI call (chunk) |
| `AiGenerator` | `resultsTo(Create\|Update\|Handle $destination)` | widened |

```php
namespace Statikbe\FilamentSolaris\Contracts;

interface RowHandler   { public function handle(RowResult $row): mixed; }
interface ChunkHandler { /** @param array<int, RowResult> $rows */ public function handle(array $rows): mixed; }
```

Return values are ignored in this spec (spec 54's `->collectResults()` stores them); the
`mixed` return type is there so that spec needs no interface change.

### `RowResult`

```php
namespace Statikbe\FilamentSolaris\Support\Batch;

final readonly class RowResult
{
    /**
     * @param  array<string, mixed>  $output
     * @param  array<int, File>  $attachments
     */
    public function __construct(
        public array $output,
        public mixed $source,
        public array $attachments,
        public int $index,
        public string $key,
        public ?string $runId,
        public array $userInput,
    ) {}
}
```

- `output` — the parsed record, **sanitized** (the generator's sanitizers run before the
  handler), identifier key removed. With `forModel()` it is the attribute array; nothing is
  written.
- `source` — the source row as given inline (a `Model` or an array); the plain-array descriptor
  on the queued worker (the row's `toArray()` snapshot, as `Create` already sends); `null` for
  `Rows::generate()`.
- `attachments` — files sent with *this row*. Always `[]` in this spec; filled by spec 53's
  per-row attachments. (Run-level `->attachments()` are not repeated here.)
- `index` — the row's position in the **whole run** (0-based, across chunks). Unlike
  `WrittenRecord::$identifier`, which restarts per AI call. For `Rows::generate()`, the position
  of the generated record in the response.
- `key` — stable idempotency key `"{runId}:{index}"`. A tracked or queued run uses its
  `SolarisBatchRun` id; an untracked inline run uses one UUID generated per run.
- `runId` — the `SolarisBatchRun` id of a tracked or queued run; `null` for an untracked inline
  run. Lets a class handler reach the run without parsing `key`.
- `userInput` — the run's user input (the values from the action's user-input modal, or
  `Rows::…->userInput()` headless); `[]` when none. Gives a class handler — the only kind a
  queued run allows — access to per-run options. *(Sten, 2026-11-29: option (a) from the
  builder check, over a separate `RunContext` argument or constructor-only context.)*
- **Serialisable** (no live model beyond `source`, which is the caller's own row) — safe to
  pass to a handler that queues its own work. Constructed by Solaris; apps don't build it.

### Semantics

- **Per row (`Handle::using`)**: called once per matched row, right after reconciliation, in
  row order. Throw → that row is a `FailedRecord` with reason `handler error: <message>`,
  counted in `failed`; the run continues.
- **Per chunk (`Handle::bulk`)**: called once per AI call with every matched row of that call
  (rows the AI failed / dropped / mismatched are not included — they are already failures).
  Not called when no row matched. Throw → **every row passed to it** becomes a `FailedRecord`
  `handler error: <message>`; `succeeded` counts none of them.
- **`succeeded`** counts rows the handler accepted (per row: did not throw; per chunk: the call
  did not throw).
- **Rows::generate() + Handle**: allowed; every generated record goes through the handler
  (`source = null`).
- **No `afterWritten` / `afterChunkWritten`** on `Handle` — the handler *is* the follow-up. Those
  stay on `Create` / `Update`.
- **Tracking, completion handlers, failure report, notifications** work as for write-back runs
  (`Inline::make()->track()`, `Queued`).
- **Identifier**: a `Handle` run always reconciles on `_index` (there is no `Update`-style PK
  mode).
- **Failure identifiers use the run-wide index**: on a `Handle` run, every `FailedRecord` (and so
  every `failure` problem row and failure-report line) carries the row's run-wide `index` as its
  identifier, not the per-call `_index` — so a failed row can be matched to the `key` an app may
  already have processed. Write-back runs keep today's behaviour. *(My call, from the builder
  check: the chunk offset therefore has to reach the processor's failure paths, not only the
  terminal.)*
- **`resultsTo(Handle)` without `inputRows()`**: like `Create`, one record is generated
  (`Rows::generate(1)`) and handed to the handler. *(My call.)*

### Validation (`InvalidArgumentException` unless noted)

1. `Handle::using()` / `Handle::bulk()` with a class-string that doesn't exist or doesn't
   implement `RowHandler` / `ChunkHandler` → thrown at construction (same pattern and wording
   style as the spec 51 write hooks).
2. `resultsTo(Handle)` with neither `forModel()` nor `->schema()` →
   `'AiGenerator: ->resultsTo(Handle::…) needs a response schema: ->forModel() or ->schema().'`
   (Both set is already rejected by spec 50 rule 7.)
3. `resultsTo(Create|Update)` still requires `forModel()` (spec 50 rule 4 — message unchanged in
   meaning; reword so it no longer reads as if every destination needs it).
4. `runQueued()` with a Closure handler → `RuntimeException`
   `'AiGenerator ->runQueued() cannot serialise a closure handler to the worker — use a class implementing RowHandler (or ChunkHandler for Handle::bulk()), or run inline.'`
   Checked in `runQueued()` beside the spec 51 guards, after the closure-sanitizer guard (order:
   sanitizer, write hooks, handler).
5. `runQueued()` validation rule 9's message ("needs `->resultsTo(Create::records() | Update::records())`")
   now also names `Handle`.

## Internals

### `RowTerminal` gains a failing chunk step

Spec 51's `RowTerminal` has `writeRow()` (may throw → row failed), `afterRow()` and
`afterChunk()` (throws → hook errors). `Handle::bulk()` needs a chunk step whose failure fails
rows. Add one, called by `BatchProcessor` after the per-row step and **before** `afterChunk()`:

```php
/** Commit the chunk's produced rows; throw to fail all of them. Write terminals: no-op. */
public function commitChunk(array $produced): void;
```

On a throw the processor turns every produced row of the chunk into a `FailedRecord` (reason
from the terminal — see below), removes them from `succeeded` and from what `afterChunk()`
receives. *(Exact shape is the builder's; the constraint is: chunk-step failure = failed rows,
hook failure = hook errors, and write terminals behave exactly as in spec 51.)*

The failure reason prefix becomes terminal-owned: `write error: ` for `RecordWriter`, `handler
error: ` for the handler terminal (a method or constant on the terminal; builder's call).

### `HandlerTerminal`

New `Support\Batch\HandlerTerminal implements RowTerminal`, built from a `Handle`:

- per-row mode: `writeRow()` sanitizes the output, builds the `RowResult`, calls the handler,
  returns the `RowResult`; `commitChunk()` no-op.
- per-chunk mode: `writeRow()` sanitizes + builds the `RowResult` only; `commitChunk()` calls the
  handler with the chunk's `RowResult`s.
- `afterRow()` / `afterChunk()` no-ops.
- class-string handlers resolved with `app()` once per terminal instance (one per run inline,
  one per job on the worker) — unlike the per-row resolution of write hooks. *(My call: a
  handler is the run's main work and may hold state across rows of a chunk.)*

**Global `index`**: `BatchProcessor` (or the terminal) needs each chunk's offset in the run. Inline,
the processor knows it while chunking; queued, each `ProcessChunkJob` gets its chunk offset at
dispatch (new job/descriptor field). `index = offset + _index`. For `writeAll()`
(`Rows::generate()`), `index` = record position, offset 0.

### Schema

- **Batched envelope for any schema**: generalise `RecordsSchemaBuilder` so it wraps either the
  `forModel()` property map (as today) or a custom per-record property map, adding the identifier
  field and the `failed[]` list. `forModel()` output is unchanged.
- **Queued custom schema**: the worker can't run the `->schema()` closure (closures don't
  serialise). At dispatch, resolve the closure once with a `JsonSchemaTypeFactory` and send the
  resolved `array<string, Type>` map in `BatchRunConfig` (verified: resolved `Type` maps survive
  `serialize()` byte-identical in their JSON schema). The worker wraps that map. The closure only
  receives the factory, so resolving it early changes nothing.
- `forModel()` + `Handle` uses the existing model schema path.

### Queued path

`BatchRunConfig` gains: the destination kind (create / update / handle-row / handle-chunk), the
handler class-string, the resolved custom schema map (nullable), the run's `userInput` (a plain
array — it is already persisted as plain data in the run row's `meta`), and the chunk offset travels per
job. `ProcessChunkJob` builds a `HandlerTerminal` instead of a `RecordWriter` for a `Handle` run.
`writeTerminal` / `modelClass` stay null for a custom-schema `Handle` run; the worker must not
require them (today it throws `'requires a model class + write terminal'`). The key uses the run
id.

## `AiGenerateAction`

```php
AiGenerateAction::make('checkPlausibility')
    ->outputSchema(fn ($s) => ['plausible' => $s->boolean(), 'reason' => $s->string()])
    ->sourceRecords(fn () => Field::query()->where('checked', false))
    ->batchSize(20)
    ->handleUsing(StoreFinding::class)         // per row: RowResult
    ->queued();

AiGenerateAction::make('checkPlausibility')
    ->outputSchema(...)
    ->sourceRecords(...)
    ->handleChunkUsing(fn (array $rows) => Finding::insert(...));   // per chunk, inline
```

- `->handleUsing(Closure|string $handler)`:
  - **without** `->sourceRecords()`: today's single call, unchanged (Closure only; receives
    `$data` / `$userInput` via Filament DI). A class-string here → `RuntimeException`
    (`'AiGenerateAction ->handleUsing(class-string) needs ->sourceRecords(); a single call takes a Closure.'`).
    *(My call: a single-call class handler would need its own interface for `$data`; not asked for.)*
  - **with** `->sourceRecords()`: per row, becomes `Handle::using(...)`. A Closure is evaluated
    with Filament DI, named injections `$result` (the `RowResult`), `$output`, `$source`,
    `$attachments`, `$userInput`; typed `RowResult $anything` also resolves. *(`$result`, not
    `$row`, as spec 41 §3.1 sketched: the spec 27 guard rejects closure parameters named `$row`
    on this action, and that guard stays unchanged — my call, from the builder check.)*
- `->handleChunkUsing(Closure|string $handler)`: becomes `Handle::bulk(...)`; requires
  `->sourceRecords()` (else `RuntimeException`); Closure injections `$rows`, `$userInput`.
- `->handleUsing()` and `->handleChunkUsing()` are mutually exclusive with each other and with
  `->createRecords()` / `->updateRecords()` (extend the existing terminal-exclusivity rule).
- Relaxed rules: `->sourceRecords()` no longer requires a write terminal when a handler is set;
  `->queued()` is allowed with a per-row/per-chunk handler (the closure check then comes from the
  generator, rule 4).
- `->outputSchema()` maps to the generator's `->schema()` for handler runs (batched envelope
  applies); `->forModel()` still works.
- `->afterWritten()` / `->afterChunkWritten()` with a handler → the existing spec 51 rule
  ("require `->createRecords()` or `->updateRecords()`") still fires.

## Testing

- `BatchProcessor` unit: `commitChunk()` failure fails exactly the chunk's produced rows (and
  removes them from `afterChunk()`); write terminals unchanged (existing tests untouched);
  reason prefix comes from the terminal.
- `HandlerTerminal` unit: per-row and per-chunk modes; sanitized `output`; identifier removed;
  `source` / `index` / `key` / `runId` / `userInput` values; class handler resolved once per terminal.
- Generator, inline: per-row + per-chunk with `->schema()` and with `forModel()`; multi-chunk run
  → `index` 0..n-1 across chunks; handler throw (per row → 1 failed; per chunk → all chunk rows
  failed); AI-failed rows never reach the handler; `Rows::generate()` + Handle; tracked run
  persists `failure` rows `handler error: …`; untracked run → `key` shares one UUID prefix.
- Generator, queued (sync queue): class handler per row + per chunk; custom schema travels
  resolved (assert the worker's schema equals the inline one); `source` is the descriptor array;
  `key` and `runId` use the run id; `userInput` reaches the worker's `RowResult`; closure handler rejected with the exact message, nothing dispatched;
  guard order (sanitizer before hooks before handler).
- `RecordsSchemaBuilder`: custom map wrapped with identifier + `failed[]`; `forModel()` output
  byte-identical to before.
- Validation 1–5.
- Action: per-row closure with each named injection (`$result`, `$output`, `$source`,
  `$attachments`, `$userInput`; a closure declaring `$row` still hits the spec 27 guard);
  per-row handler calls are recorded on `AiGenerateActionFake` like the single-call handler; class handler queued; `handleChunkUsing`;
  single-call `handleUsing` unchanged (existing tests pass unedited); class-string without source
  → exact message; exclusivity; `afterWritten` + handler still rejected.

## Docs

- `documentation/ai-generator.md`: "Send results to your code" section — `Handle::using` /
  `Handle::bulk`, `RowResult` fields (incl. "index runs across the whole run", "key for
  idempotency"), failure semantics, class-string for queued, custom schema in batched mode.
- `documentation/ai-generate-action.md`: per-row `->handleUsing()`, `->handleChunkUsing()`,
  queued handler runs.
- CHANGELOG *Unreleased*: Added.
- `specs/status.md`: renumbering (52 handler destinations, 53 one call per row, 54 retries /
  queue options), roadmap progress; spec 41 §7 steps 3–4 partially done.

## Deviations from the design

1. `BatchRunConfig` expresses the destination kind through the existing `writeTerminal` plus new
   `handler` / `handlerPerChunk` fields, not a single kind field.
2. `userInput` is sent to the queue worker only for Handle runs; write-back payloads are unchanged.
3. Class handlers are not recorded on the action fake (they must stay queueable);
   `assertRowsHandled` covers Closure handlers.
4. The obsolete test "errors when ->sourceRecords() is combined with ->handleUsing()" was removed;
   this spec dropped that rule.
5. `Rows::generate()` on handler runs: `RowResult::$index` is the record's position, not the echoed `_index`.

## Non-goals

- One call per row, per-row attachments, per-row queued jobs (spec 53).
- `->tries()` / backoff, `->collectResults()`, queue targeting, `->completionMessage()` (spec 54).
- A custom `RowResult` class hook.
- Changing `WrittenRecord::$identifier` to a run-global index.

## Left to the builder

1. Exact `RowTerminal::commitChunk()` signature and how the reason prefix is exposed.
2. Whether the chunk offset travels on the job, the descriptor or `BatchRunConfig`.
3. Namespace of `RowHandler` / `ChunkHandler` (spec 51 put hook contracts in `Contracts\`).
4. Wording of messages not fixed above.
