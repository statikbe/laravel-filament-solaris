# 49 — `forModel()` and `sanitize()` on single calls; guard batch-only setters

> **Status:** Implemented (2026-11-23).
> **Date:** 2026-11-23.
> **Context:** Open question since the spec 43 review; noted again in [48](48-aiformaction-routing.md)
> (non-goals). Umbrella: [36](36-ai-generator-service.md). Sanitizers: [40](40-sanitizers.md).
> The longer-term fix for the batch-only setters is [41](41-handler-terminal-and-agent-reuse.md) §4.6.

---

## Problem

`AiGenerator::runInline()` has two modes. With a write terminal (`createRecords()` /
`updateRecords()`) it runs the batch path, where `forModel()` builds the response schema from the
model's columns and `sanitize()` / `sanitizeField()` clean each row in `RecordWriter` before it is
saved. **Without** a write terminal it makes one structured call (`runSingleStructuredCall()`),
which only reads the `->schema()` closure. `forModel()` and the sanitizers are silently ignored:

```php
$result = AiGenerator::make()
    ->prompt('Draft a product description')
    ->forModel(Product::class)          // ignored: no schema from the model
    ->sanitize(new StripTagsSanitizer)  // ignored: raw HTML comes back
    ->runInline();
```

The sanitizer case is a security trap: spec 40 closed a stored-XSS gap, and a headless caller who
adds `->sanitize()` and then saves `$result->data` believes it is clean. Neither action hits this
today (`AiGenerateAction` always has a terminal or handler; `AiFormAction` sanitizes itself and
since spec 48 passes `->schema()`).

The same silent-ignore applies to the other batch-only setters on a single call.

## Goals

- A single call honours `forModel()` (with its column modifiers) and the sanitizers.
- Every setter that a single call cannot honour throws instead of being ignored.
- No behaviour change for calls that already work (batch path; single calls with `->schema()` and
  no batch-only setters; `AiFormAction`; `AiGenerateAction`).

## Non-goals

- Mode-scoped configuration objects (spec 41 §4.6). This spec's guard is the stopgap they replace.
- Sanitizing `GenerationResult::$response` (the raw laravel/ai response).

## Approaches

1. **Make both work on the single call** *(chosen for both)* — `ModelSchemaResolver::resolve()`
   already builds one row's schema (the batch path wraps that same output in `records[]`), and
   `SanitizerExecutor::execute(array)` is exactly what `RecordWriter` runs per row.
2. **Throw when either is set without a terminal** — cheap and honest, but removes a real use (one
   model-shaped, sanitized answer without persisting it). Kept only for the setters a single call
   genuinely cannot honour (§3).
3. **Document it** — leaves the sanitize trap. Rejected.

## Design

### 1. `forModel()` on a single call

When `runSingleStructuredCall()` runs with `$this->modelClass` set and no `->schema()` closure, the
schema resolver is:

```php
fn (JsonSchemaTypeFactory $s): array => (new ModelSchemaResolver)->resolve(
    $s, $this->modelClass, $this->onlyColumns, $this->exceptColumns, $this->columnHints, $this->columnEnums,
)
```

— a flat object of the model's columns, with `only()` / `except()` / `columnHints()` /
`columnEnums()` applied exactly as on the batch path. No identifier key (there is no row to
reconcile).

**`forModel()` and `->schema()` both set on a single call → `InvalidArgumentException`**
(`'AiGenerator: ->forModel() and ->schema() both define the response schema; use one.'`). No
silent precedence rule — that is the class of bug this spec removes. On the batch path the
existing behaviour is unchanged (builder: confirm what the batch path does today with both set and
leave it as is; note it in the report).

The resolved schema is also what `logPrompt()` logs (spec 48).

### 2. `sanitize()` / `sanitizeField()` on a single call

After the response is obtained — on the real path **and** the `singleResponseGenerator()` seam —
`GenerationResult::$data` is `$this->resolveSanitizers()?->execute($data) ?? $data`.
`GenerationResult::$response` stays the raw laravel/ai response, untouched; the docs say so
(`$data` is the cleaned output, `$response` is for callers who want the model's raw answer).
`logResponse()` logs the raw data (as before), not the sanitized one *(my call: the log is for
debugging what the model returned)*.

Closure sanitizers are fine on a single call (they only fail on `runQueued()`, which already
guards that).

### 3. Guard the batch-only setters

A single call (`runInline()` without a write terminal) throws `InvalidArgumentException` when any
of these was set:

| Setter | Why it cannot apply to one call |
|---|---|
| `sourceRecords()` | records loop input |
| `count()` | number of rows to generate |
| `batchSize()` | rows per AI call |
| `promptContextColumns()` | per-row prompt context |
| `userInput()` | from-scratch batch prompt input |
| `trackBatchRuns()` | persists a batch run row |
| `onCompletion()` | batch completion handlers |
| `withFailureReport()` | batch failure report |

Message names the setter(s) and the fix, e.g.
`'AiGenerator: ->batchSize() only applies with a write terminal (->createRecords() / ->updateRecords()); it is ignored on a single call.'`
When several are set, one exception lists them all.

**"Was set"**, not "differs from the default": `count()` defaults to 1 and `batchSize()` to 10, so
the guard needs explicit tracking (e.g. a `protected array $batchOnlySet = []` filled by each
setter). Calling a setter with its default value still counts as set — the caller asked for batch
behaviour.

The check runs at the top of the single-call path (after the existing conversational guard), so a
misconfigured call fails before any AI request. `AiGenerateAction` does not trip it (checked
2026-11-23): its single-call path (`runSingleCallViaGenerator()`, used by `handleUsing()`) sets
only `prompt` / `schema` / provider / timeout / options / attachments / event source / livewire /
user — never a batch-only setter and never `forModel()` (it turns its own `forModel()` into a
`->schema()` closure). Its batch-only setters are only called on the write-terminal paths.

## Acceptance

- Single call + `forModel(Product::class)` (test model) → the agent receives a schema with the
  model's fillable columns; `only()` / `except()` / `columnHints()` / `columnEnums()` honoured.
- Single call + `forModel()` + `->schema()` → `InvalidArgumentException`, no AI call.
- Single call + `sanitize(StripTagsSanitizer)` → `$result->data` stripped; `$result->response`
  raw. Same via `sanitizeField()`, and same on the seam path.
- Single call + each batch-only setter → `InvalidArgumentException` naming it, no AI call; two
  setters → one exception naming both.
- The whole existing suite passes unchanged (922 at time of writing); in particular every
  `AiGenerateAction` and `AiFormAction` test.
- PHPStan level 5, Pint clean.

## Docs

- `documentation/ai-generator.md`: single calls with `forModel()` and sanitizers; `$data` vs
  `$response`; the batch-only setters list and that they throw without a write terminal.
- CHANGELOG *Unreleased* — note the new exceptions as a behaviour change for headless callers.
- `specs/status.md`: close the open `runInline()` question with a pointer here.

## Implementation notes

- **Deviation (a):** on the batch path `->schema()` is silently ignored when `forModel()` is set. Pinned unchanged here; to be resolved with spec 41 §4.6 (mode-scoped configuration objects).
- **Finding (b):** strings nested in arrays are not sanitized. This is pre-existing in `SanitizerExecutor` / `RecordWriter` and now also applies to single calls.
