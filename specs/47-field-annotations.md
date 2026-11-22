# 47 — Field annotations: per-field metadata as form hints

> **Status:** Implemented (2026-11-22).
> **Deviation:** the template walk uses `getComponents()` / key-less `getChildSchema()` (not `getFlatFields()`), because `getFlatFields()` caches empty repeater items on templates and crashed nested repeaters.
> **Date:** 2026-11-22.
> **Context:** Step 4 of [42](42-field-metadata-and-selection.md) §8 (§4.3, "Form field").
> Builds on [45](45-field-metadata-core.md) (the `FieldMetadata` mechanism) and
> [46](46-metadata-presets.md) (the evidence / confidence presets and badges).

---

## Goal

Make per-field metadata visible **in the form itself**, beside each field the AI filled,
using Filament's `hint()` / `hintColor()` / `hintIcon(tooltip:)`. Today, without a preview,
metadata reaches only `afterFieldsWritten()` and the user sees nothing; with a preview, the
badges vanish the moment the modal closes. Opt-in; an action without `->annotateFields()`
behaves exactly as today.

## Non-goals

- **No persistence.** An annotation lives in Livewire state until the field is edited or the
  page reloads. Keeping metadata beyond that is the consumer's job, through
  `afterFieldsWritten($values, $metadata)` — unchanged from 42 §4.4.
- **No `AiGenerateAction` support.** It writes records, not form fields.
- **No per-field opt-in.** Target fields need no changes; the action is the only switch.

## API

```php
AiFormAction::make('analyze')
    ->targetFields(['summary', 'category'])
    ->prompt('Analyze the article.')
    ->fieldMetadata(EvidenceMetadata::make(reasoning: true))
    ->annotateFields();                    // the preset's annotation per field

// Override per action (mirrors fieldMetadataBadge()):
->annotateFields(fn (array $metadata, string $fieldName, mixed $value) =>
    new FieldAnnotation(color: 'success', text: 'From source', icon: Heroicon::ShieldCheck,
        tooltip: $metadata['reasoning'] ?? null))

->annotateFields(false)                    // off (default)
```

`annotateFields(bool|Closure $annotate = true): static`. The closure is evaluated through the
action's `evaluate()` with `$metadata`, `$fieldName` and `$value` by name plus Filament's usual
injections, and returns a `FieldAnnotation` or `null` (no annotation for that field). Anything
else throws `InvalidArgumentException`, as `fieldMetadataBadge()` does.

Name kept from spec 42 §9.1 (`annotateFields()` — not `hint()`, which already means the
*prompt* hint on `ComponentFactory`).

## Design

### 1. `FieldAnnotation` value object

```php
final readonly class FieldAnnotation
{
    public function __construct(
        public string $color,
        public string $text,
        public string|BackedEnum|null $icon = null,
        public ?string $tooltip = null,
    ) {}
}
```

Modelled on Pacioli's `App\Filament\Support\FieldAnnotation`. Plain data, because it has to
survive in Livewire state (a badge `Component` cannot). Needs `toArray()` / `fromArray()`
for storage; an enum icon is stored as its value plus class name, or resolved to a string
— builder's call, as long as it round-trips.

### 2. `FieldMetadata::annotation()` hook

```php
public function annotation(array $metadata): ?FieldAnnotation   // default: null
```

Next to `badge()` and `startsSelected()` (spec 46 §1). `VocabularyMetadata` implements it
from the **same case** its `badge()` uses — label (`HasLabel` or case name), colour
(`HasColor` or `gray`), icon (`HasIcon` if present, else none) — so the form and the preview
say the same thing. The tooltip is the `reasoning` key when present, else none.
`ClosureFieldMetadata` returns `null` (closure-defined keys have no vocabulary); such
actions annotate through the `annotateFields(Closure)` override.

### 3. Storage — on the host trait

`InteractsWithSolarisPreview` gains:

```php
/** @var array<string, array{annotation: array<string, mixed>, value: mixed}> absolute state path => entry */
#[Locked]
public array $solarisFieldAnnotations = [];
```

Locked for the same reason as `solarisPreviewData` (spec 45): server-only writes. Keyed by
the field's **absolute** state path (e.g. `data.summary`, `data.items.{uuid}.name`). The
entry stores the annotation *and the field's state as read back after the write* — i.e. after
transform + sanitize **and** Filament's state casts (an int option key becomes `"2"`, a numeric
input `5.0`), so the render check compares like with like. *(Corrected 2026-11-22 after the
final review: storing the pre-cast value hid every annotation on cast fields.)*

**Written by the action** in both write paths:

- direct write — `writeResults()` in `HasPromptPipeline`, next to each `$set`;
- preview Accept — `acceptPreview()`, only for the fields actually written (ticked + fixed).

Each run **replaces** the entries for its own target fields (a re-run without metadata for a
field clears that field's stale entry). Entries for other fields are untouched. Fields that
failed or were deselected get no entry.

**Host trait required.** `->annotateFields()` needs the trait even without a preview.
`validatePreviewConfiguration()` (`SolarisAction.php:149`) extends its check to
`shouldPreview() || annotating`, with a message that names `annotateFields()`.

`annotateFields()` without `fieldMetadata()` throws at run time (`InvalidArgumentException`)
— there is nothing to annotate from. *(My call.)*

### 4. Rendering — hint closures on template fields

Filament rebuilds the schema on every request (`$cachedSchemas` is protected, not
Livewire state), so a hint set on a field after `$set` shows for one render only. Instead,
the host trait re-applies the annotations on every render:

- **Hook:** Livewire's trait-scoped `renderingInteractsWithSolarisPreview()`, so a page's own
  `rendering()` is not shadowed. Runs only when `$solarisFieldAnnotations` is non-empty.
- **Template fields, not instances.** Repeater items are fresh clones of
  `getChildSchema()` made on every `getItems()` call, so a field found by
  `getComponentByStatePath()` is *not* the instance that renders. The trait therefore wraps
  the hint of the **template** fields once per request: the form's fields, plus the child
  schemas of repeaters (and Builder blocks, recursively). Every clone inherits the wrapper.
- **Self-lookup.** The wrapper closure finds its annotation by the evaluating component's
  own `getStatePath()`. It shows the annotation only when an entry exists **and** the field's
  current state still equals the stored value; otherwise it returns the consumer's hint
  untouched. Fields without an entry are unaffected.
- **Idempotent.** Mark wrapped fields (e.g. `meta('solaris.annotated', true)`) so a second
  pass in the same request doesn't double-wrap.

### 5. Merge, never clobber

The wrapper reads the consumer's **raw** hint configuration and evaluates it itself.

| Slot | Consumer set it | Consumer didn't |
|---|---|---|
| `hint` text | `"{theirs} · {ours}"` | ours |
| `hintColor` | theirs | ours |
| `hintIcon` | theirs | ours |
| `hintIconTooltip` | theirs | ours |

*(My call: only text appends; every other slot defers to the consumer.)* `hintActions` are
never touched.

### 6. Lifetime

Until the user edits the field: the comparison against the stored value makes the
annotation disappear on the first render after an edit, for `live()` and non-live fields
alike. Typing the AI's value back brings it back. The entry itself stays until the next run
for that field or a page reload — no `updated` hook needed.

## Spike findings (2026-11-22, throwaway, not committed)

A fixture with a hinted `Textarea` and a `Repeater` proved:

- plain field — the annotation survives unrelated later requests, merges with the consumer's
  `hint()`, clears on edit and returns on undo;
- repeater — decorating the instance from `getComponentByStatePath()` does **not** render;
  decorating the template from `getChildSchema()` with a self-lookup closure does.

## Left to the builder

1. **Reading the consumer's raw hint.** The properties on `HasHint` are protected and the
   getters evaluate. The spike read them via a bound closure. Look for a cleaner route
   first; if none, isolate the bound-closure read in one small helper with a test that
   breaks loudly if Filament renames the properties.
2. **Which schemas to walk.** The spike walked `$this->form` only. Resource pages, relation
   managers and custom schema names need the schema the action wrote into. Recommended:
   store the schema name/key with the entries at write time (the action already resolves it
   in `resolveFormSchemaComponent()`), then walk that schema.
3. **Builder blocks and nested repeaters** — not spiked; expected to work with the same
   template recursion. Cover with tests.
4. **Value comparison.** Strict `===` worked in the spike. Verify for `Select`, `Toggle`,
   `CheckboxList` (array order) and numeric inputs after a Livewire round-trip; relax per
   type only if a test shows a false "edited".

## Testing

- Direct write: annotation renders beside the field; survives an unrelated request; clears on
  edit; returns on undo.
- Preview Accept: only written fields annotated; deselected fields not.
- Merge table: each slot, with and without a consumer value; consumer closure hints keep
  working.
- Repeater (and Builder) fields annotated per item.
- Re-run replaces stale entries; a field that failed gets no entry.
- Override closure: `$metadata` / `$fieldName` / `$value` injected; `null` → none; non-
  `FieldAnnotation` → throws.
- Preset annotations: evidence and confidence match their badge case; reasoning → tooltip.
- Config errors: `annotateFields()` without `fieldMetadata()`; missing host trait.
- `$solarisFieldAnnotations` is `#[Locked]` (client write rejected).

## Docs

`documentation/ai-form-action.md`: a "Field annotations" section after badges — the opt-in,
the override, the lifetime (until edited, not persisted; save via `afterFieldsWritten()`),
the merge table, the host-trait requirement. CHANGELOG *Unreleased*.
