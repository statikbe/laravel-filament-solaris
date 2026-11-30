# 53 — One call per row, per-row attachments, one job per row

> **Status:** Implemented (2026-11-30), branch `feature/one-call-per-row`, not merged.
>
> **Deviations from the design:**
> - Queued: the per-row jobs and their serialised row files are collected and sent in one `Bus::batch` (adding jobs one at a time breaks sync-queue finalisation), so base64 row files are held in memory until dispatch.
> - A new internal seam `rowResponseGenerator()` carries per-row responses; the batched `responseGenerator()` cannot carry per-call files, and setting only the batched seam on a per-row run throws.
> - Queued per-row runs serialise the run-level files before creating the run row, so a run-level abort leaves no orphan run.
> - A closure-gated `->onePerCall()` that resolves false ignores `->rowAttachments()`.
>
>
> **Date:** 2026-11-30.
> **Context:** Fourth implementation spec of roadmap step 1 in [`status.md`](status.md), after
> [52](52-handle-destinations.md) (handler destinations). Builds the fan-out mode decided in
> [41](41-handler-terminal-and-agent-reuse.md) §3.1 / §3.3 / §6.1 and named in
> [50](50-generator-run-api.md) (`Rows::…->onePerCall()`, `->attachments(Closure $perRow)`,
> action `->onePerCall()` / `->rowAttachments()`). Next: 54 (retries, idempotency,
> `collectResults()`, queue options, `completionMessage()`), then release 0.5.

---

## Why

Pacioli's natural shape is one AI call per uploaded invoice, each with its own PDF attached, the
result handed to its own service, on a queue ([41](41-handler-terminal-and-agent-reuse.md) §1).
Today every call carries several rows and the same run-level files, so a document-per-call
workflow is impossible. Spec 52 made the handler a destination; this spec makes the row itself
the unit of an AI call.

## Decisions

1. **A distinct mode, not `perCall(1)`** ([41](41-handler-terminal-and-agent-reuse.md) §6.1): no
   `## Records` list, no identifier echo, the response schema as-is, its own failure semantics.
2. **Works with every destination** — `Create`, `Update` and `Handle` (Sten, 2026-11-30).
3. **Per-row attachments resolve in-request**, not lazily on the worker
   ([41](41-handler-terminal-and-agent-reuse.md) §3.3).
4. **The action's `rowAttachments()` closure receives `$source`**, not `$row` — the spec 27 guard
   that rejects `$row` on this action stays untouched, and `$source` matches
   `RowResult::$source` (Sten, 2026-11-30).

## API

```php
AiGenerator::make()
    ->prompt('Propose a booking for this invoice.')
    ->schema(fn (JsonSchemaTypeFactory $s) => [/* proposal fields */])   // or ->forModel(...)
    ->attachments([$vatRules])                                           // run-level: every call
    ->inputRows(Rows::from($documents)
        ->onePerCall()
        ->context(['supplier', 'received_at'])
        ->attachments(fn (StagedDocument $doc) => [$doc->pdf()]))
    ->resultsTo(Handle::using(CreateProposal::class))     // or Create::records() / Update::records()
    ->runQueued();
```

| Object | Method | Notes |
|---|---|---|
| `SourceRows` | `->onePerCall(): PerRowSource` | switches the source to one call per row |
| `PerRowSource` (new, extends `Rows`) | `->context(array $columns)`, `->userInput(array $input)`, `->attachments(Closure(mixed $row): array<int, File> $perRow)` | no `perCall()` |

- **Type-level:** `onePerCall()` returns a new `PerRowSource` (a sibling of `SourceRows` under
  `Rows`; `SourceRows` is `final`) carrying the source, context and
  user input already set; `->attachments()` exists only there; `PerRowSource` has no
  `perCall()`. Calling `onePerCall()` after an explicit `->perCall(n)` throws
  `InvalidArgumentException('AiGenerator: ->onePerCall() and ->perCall() are mutually exclusive.')`.
  *(My call: an explicit `perCall()` would otherwise be silently dropped.)*
- **`->attachments()` closure**: receives the source row as given (a `Model` or an array);
  returns `File` or `File[]` (a single `File` is wrapped). Returning anything else → the row
  fails with `attachments error: <message>` (see Failures).
- **Run-level `->attachments()`** on the generator are still sent with every call, before the
  row's own files.
- `Rows::generate()` has no `onePerCall()` (unchanged `GeneratedRows`).

## How one call works

- **Prompt**: the instruction (string / View / Closure — the Closure still receives `$rows`, an
  array with the one row, filtered to the context columns exactly as in batched mode), plus the
  user-input block as today, plus a single `## Record` block with that row's context columns. No
  `_index`, no "echo the identifier" / `failed[]` instructions. *(My call: one closure signature
  everywhere.)*
- **Schema**: the response schema **as-is** — `->schema()`'s map, or the `forModel()` property
  map (same `only`/`except`/hints/enums) — with **no** `records[]` / `failed[]` envelope and no
  identifier field.
- **Response**: one object; its parsed array is the row's `attrs` (sanitized by the destination
  as today).
- **Destinations**:
  - `Create` creates one record from the response.
  - `Update` updates the row's own model (inline: the live `Model`; queued: re-fetched by the
    primary key in the descriptor, as today). No primary-key echo is involved.
  - `Handle` builds a `RowResult` whose `attachments` are **the row's own files** (resolved
    `File` objects; run-level files are not repeated).
  - Spec 51's `afterWritten` / `afterChunkWritten` work unchanged; in this mode a "chunk" is one
    row, so `afterChunkWritten` receives a one-element array per call. `Handle::bulk()` likewise
    receives one `RowResult` per call. *(Documented, not prevented.)*
- **Identifiers**: run-wide — `index` / failure identifier = the row's position in the run (for
  every destination in this mode, since there is no per-call `_index`).
- **Failures** — a row fails (a `FailedRecord`, counted in `failed`, `failure` problem row, in the
  failure report) when:
  - resolving its attachments throws → `attachments error: <message>` (no AI call is made);
  - its AI call throws, or returns no payload / one that isn't a JSON object →
    `AI call error: <message>` *(wording: builder's call, keep a stable prefix)*. An empty object
    `{}` / `[]` is a **valid** (empty) result, not a failure — consistent with the batched mode and
    with `AiGenerateActionFake::fake()`'s default `[]`. *(My call, from the builder check.)*;
  - the destination fails → `write error: …` / `handler error: …` as today.
  The model cannot report a row as failed in this mode (there is no `failed[]` list); a handler
  that wants to reject a result throws.

## Execution

- **Inline**: rows run one after another, in source order. Each row's attachments are resolved
  just before its call. *(My call: resolving all up front would hold every file in memory for the
  whole run; both are "in-request".)* No parallel calls (non-goal).
- **Queued**: one `ProcessChunkJob` per row. At dispatch each row's attachments are resolved and
  serialised with the existing rules (`File::toArray()`; non-`Arrayable` files and `local-*` paths
  rejected). **Any per-row attachment problem fails only that row**: a throwing closure, a
  non-serialisable file or a `local-*` path → the row is **not** dispatched and is recorded on the
  run as a failed row (`attachments error: <message>`, the message naming the problem as the
  run-level check does), through the run's `DatabaseBatchSink`. Rows are resolved and dispatched
  one by one (no need to hold every file payload at once). *(My call: one bad document must not
  abort dispatching the other 199. Run-level `->attachments()` problems still abort the whole
  `runQueued()` as today.)* If **every** row fails at dispatch, no job is dispatched and the run is
  finalised immediately (status, `SolarisBatchCompleted`, completion handlers) as `FinalizeRun`
  would. *(My call.)* The job carries the
  row descriptor, its serialised files and its offset (= position). The run's `total` = row
  count. Queue name / connection / throttle are spec 54.
- **Tracking, completion handlers, failure report, notifications** unchanged.

## Internals

- **`BatchProcessor::processEach(iterable $rows, Closure $callOne, int $startOffset = 0): void`**
  (name: builder's call) — for each row: build its identifier (`startOffset + position`), call
  `$callOne($row)` → parsed array (or throw), then pass it through the existing `writeRows()`
  path as a one-row chunk (so `commitChunk` / `afterRow` / `afterChunk` / prefixes / run-wide
  handling are reused), recording one `BatchOutcome` per row to the sink. A throw from
  `$callOne` → `FailedRecord` with the reasons above.
- **Run-wide identifiers in this mode for every terminal**: `RecordWriter` keeps chunk-local
  identifiers in batched mode, but `processEach()` always passes the position (there is nothing
  chunk-local). *(My call.)*
- **Attachments to the terminal**: `RowTerminal::writeRow()` gains a way to receive the row's
  files (e.g. a trailing `array $attachments = []` parameter); `HandlerTerminal` puts them in
  `RowResult::$attachments`; `RecordWriter` ignores them. `RowResult::$attachments` docblock →
  `array<int, File>`.
- **Prompt**: a single-record variant of `BatchPromptBuilder` (same user-input and context-column
  filtering, `## Record` block, no batch instructions).
- **Schema**: a non-envelope resolver beside `resolveBatchSchemaResolver()`; queued custom schema
  still resolved at dispatch (spec 52) and used **without** `buildFromProperties()` wrapping.
- **`BatchRunConfig`**: a `onePerCall` flag; the job gets its row's serialised files (existing
  `attachments` field holds run-level files; add a per-row field) — builder's call on shape.
- **Fake**: in this mode each `AiGenerateActionFake` response (`fake()` / `fakeEach()`) is the
  **single object** for one row, not a `records` envelope; `recordCall()` records the row's
  files in `attachments` (run-level + row) and the row in `batch`.

## `AiGenerateAction`

```php
AiGenerateAction::make('proposeBookings')
    ->outputSchema(fn ($s) => [...])
    ->userInputSchema([FileUpload::make('invoices')->multiple()->disk('local')->directory('invoices')])
    ->sourceRecords(fn (array $userInput) => collect($userInput['invoices'])->map(fn ($path) => ['path' => $path]))
    ->onePerCall()
    ->rowAttachments(fn (array $source) => [Document::fromStorage($source['path'], disk: 'local')])
    ->handleUsing(CreateProposal::class)
    ->queued();
```

- `->onePerCall(bool|Closure $condition = true)` — requires `->sourceRecords()`; with
  `->batchSize()` → `RuntimeException('AiGenerateAction ->onePerCall() and ->batchSize() are mutually exclusive.')`;
  without a source → `RuntimeException('AiGenerateAction ->onePerCall() needs ->sourceRecords().')`.
- `->rowAttachments(Closure $perRow)` — requires `->onePerCall()`
  (`RuntimeException('AiGenerateAction ->rowAttachments() needs ->onePerCall().')`); evaluated with
  Filament DI per row, named injections `$source` and `$userInput`. A closure declaring `$row`
  still hits the spec 27 guard.
- Works with `->createRecords()`, `->updateRecords()`, `->handleUsing()` /
  `->handleChunkUsing()`, inline and `->queued()` (the attachments closure runs at dispatch, so
  it may be a Closure even when queued).
- The reference scenario above goes in the action docs.

## Testing

- `BatchProcessor::processEach()` unit: one call per row; identifiers = offset + position;
  call failure → failed row with the stable prefix; the rest continue; attachments reach the
  terminal; `afterChunkWritten` / `bulk` get one element per row.
- Prompt: `## Record` block with only context columns; no batch instructions; closure receives
  `$rows` with one row.
- Schema: no envelope, for `->schema()` and `forModel()`.
- Generator inline, for **each destination** (`Create`, `Update`, `Handle::using`,
  `Handle::bulk`): one call per row (fake call count = rows); `Handle` `RowResult::$attachments`
  = the row's files (run-level files sent to the call but not in `RowResult`); a throwing
  attachment closure fails only that row, with no AI call for it; an AI error on row 2 fails only
  row 2; `index` = position.
- Generator queued (sync queue): one job per row; per-row files serialised and rehydrated on the
  worker; a `local-*` per-row file → that row recorded failed (`attachments error: …`), others
  dispatched; an attachment closure throwing at dispatch → same; every row failing at dispatch →
  run finalised with no jobs; run-level `local-*` attachment still aborts `runQueued()`;
  an empty `{}` response is a valid result;
  offsets = positions; custom schema without envelope on the worker.
- Validation: `onePerCall()` after `perCall()`; action rules above.
- Action: reference scenario inline and queued with a class handler; `rowAttachments` with
  `$source` + `$userInput`; `$row` still rejected; `createRecords()` + `onePerCall()`.
- Existing batched-mode tests pass unedited.

## Docs

- `documentation/ai-generator.md`: "One call per row" section — when to use it, per-row
  attachments, prompt/schema differences, failure semantics, queued behaviour.
- `documentation/ai-generate-action.md`: `->onePerCall()` / `->rowAttachments()` with the invoice
  reference scenario.
- CHANGELOG *Unreleased*: Added. `specs/status.md`: roadmap progress.

## Non-goals

- Parallel / concurrent calls inline.
- Lazy (worker-side) attachment resolution.
- Retries / backoff, `collectResults()`, queue targeting / throttle, `completionMessage()` (spec 54).
- Letting the model report a row as failed in this mode.

## Left to the builder

1. Names and exact signatures of `processEach()` and the attachments parameter on `RowTerminal`.
2. `BatchRunConfig` / job shape for the per-row files and the `onePerCall` flag.
3. Exact wording of the AI-call-error prefix and messages not fixed above.
