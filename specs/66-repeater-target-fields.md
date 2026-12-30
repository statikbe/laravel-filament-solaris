# 66 — Repeater as a target field (first step towards Builder)

> **Status:** Proposal (2026-12-30), not implemented. Open decisions in §8.
> **Context:** found while planning Solaris in Manabi: a dictation word list is a relationship
> `Repeater` of `text` + `answer`, and `AiFormAction` cannot fill it. Builder (content blocks) has
> the same problem plus block types; §7 says what this spec must leave open for it.

---

## Goal

An `AiFormAction` can target a `Repeater`: the AI returns a list of items, each constrained by the
item's own fields, and the items land in the form for the user to check and save.

```php
AiFormAction::make('words')
    ->attachmentFromUserInput('photo')
    ->targetField('words')                                // a Repeater
    ->targetItemFields('words', ['text', 'answer'])       // optional: default = every supported field
    ->targetItems('words', RepeaterWrite::Append)         // default
    ->prompt('List every word in the first column of this worksheet.')
    ->withPreview();
```

## Non-goals

- Builder blocks (§7).
- Updating existing items in place, matched by key (§8.2).
- Queued form filling. Long runs belong to `AiGenerateAction` and its review page.
- Generating files inside items.

## Today

- `config('filament-solaris.factories')` has no entry for `Repeater`, so `ComponentFactoryResolver`
  throws "No AI factory registered".
- `HasPromptPipeline::writeResults()` replaces a field's whole state with `$set($fieldName, $value)`.
  Fine for a scalar field, dangerous for a repeater (§3).
- As a source field a repeater falls back to `TextFactory`, which is not built for arrays.

## Design

### 1. Schema: `RepeaterFactory`

`responseSchema()` returns an array of objects. Each property comes from the child field's own
factory, so a `Select` in an item stays limited to its options, as at the top level.

- Walk the **template** with key-less `getChildSchema()` and `getComponents()`, through layout
  components. Not `getFlatFields()`: on a template it caches empty nested items (spec 47).
- Skip fields that are hidden, disabled or not dehydrated, and components without a factory. File
  fields are always skipped. A field named in `targetItemFields()` that is skipped throws instead.
- `->simple()` repeaters: the schema is an array of the single field's type.
- `minItems()` / `maxItems()` go in the description, and are enforced after the call: extra items are
  dropped and reported. Provider support for array bounds in structured output varies.
- Nested repeaters recurse through the same factory, with a depth limit (default 2).
- Option closures that read sibling fields (`$get('type')`) have no item to read from on a template.
  Document it; `targetScope()` is the way out.

### 2. Values

`toFormValue()` returns a plain list of items, each value passed through its child factory. It does
**not** assign item keys or merge.

An item with a value that cannot be converted keeps its other values. An item with no usable value is
dropped. The notification says how many items were added and how many were dropped.

### 3. Writing: never delete by accident

On a `->relationship()` repeater, existing items are keyed `record-{id}`. `saveToRelationship()`
deletes every existing record whose key is missing from the state. **Replacing the state therefore
deletes the records on save**, with whatever cascades from them. In Manabi that is every attempt
children made at that word, because `dictation_attempts` cascades on delete.

So writing is explicit, through `Enums\RepeaterWrite`:

| Mode | Effect |
|---|---|
| `Append` (default) | existing items and their keys stay, new ones go at the end |
| `Replace` | existing items are removed from the form; saving deletes their records |

- `Replace` on a relationship repeater with existing records needs `->withPreview()`, and the preview
  says how many items will be removed. Without a preview it throws at configuration time.
- `Append` drops the untouched blank item that `defaultItems(1)` adds, never a `record-*` item.
- New items follow Filament's own add action: a key from `generateUuid()`, `fill()` on the item's
  child schema so field defaults apply, then the AI values on top.
- `isAddable()` and `isDeletable()` are respected.
- Merging happens at **write time**, against the form as it is then. Merging when the preview is
  stored would lose edits, and append twice after a refinement.

This needs one new seam, because a factory cannot influence how its value is written today:

```php
interface WritesFieldState
{
    /** Write the converted value into the live component. */
    public function writeState(mixed $formValue, LivewireComponent $livewire): void;
}
```

`writeResults()` calls it when the factory implements it, and `$set()` otherwise. It is opt-in, like
the interface split proposed in `missing-features.md` #10, so custom factories keep working.

### 4. Preview

- `toPreviewDisplay()` renders a table, one row per item, using the child fields' labels. Child
  displays are escaped, also when a child factory returns HTML.
- Refinement works unchanged: the AI returns the full list again and the preview is replaced.
- `selectableFields()` ticks the repeater as a whole. Ticking single items is a follow-up.
- `solarisPreviewData` can be changed by the client. On accept, take the write mode and the item
  fields from the action's config, drop unknown item fields, and reject client-supplied item keys.

### 5. Sanitizers, metadata, source

- `sanitizeField('words.*.text', …)` runs per item. `sanitize()` runs on every string value in the
  items, so a repeater does not open a gap in the XSS protection.
- `fieldMetadata()` and `annotateFields()` cover the repeater as a whole. The annotation decorator
  already handles item templates, so per-item metadata can follow later.
- `toPromptContext()` gives the items as a compact list with labels, without item keys or record ids.
  This also makes a repeater usable as a source field.

### 6. Tests

- Schema: plain, simple, nested, layout components inside items, `Select` options, skipped fields.
- Write: append keeps `record-*` keys; the blank default item is dropped; field defaults apply; an
  `orderColumn` is right after saving; `maxItems`.
- **Save round trip on a relationship repeater:** append deletes nothing, replace deletes exactly
  the removed records.
- Preview: accept, refine then accept (no double append), form edited while the preview is open,
  tampered preview data.
- `AiFormAction::fake()` with a list of items.

## 7. What Builder needs from this

Builder items are `{type, data}`, and each block type has its own fields.

- **Reusable as is:** the template walk, item writing, `WritesFieldState`, preview rows and `*`
  sanitizer paths. Keep them in a shared concern (`Factories\Concerns\WritesItems`), not in
  `RepeaterFactory`.
- **New:** a schema per block type. That means `anyOf`, whose support differs per provider, or one
  object with a `type` enum and nullable fields. Needs a spike per provider.
- **Different use case:** translating content blocks must keep the structure and change only the
  text. That is an update in place, so it needs matching by key (§8.2) first.

## 8. Decisions to take (Sten)

1. **Default write mode.** Proposed: `Append`, as it can't delete anything.
2. **Update in place.** Proposed: a separate spec after this one. The AI would get short temporary
   keys instead of record ids.
3. **Default item fields.** Proposed: every supported field, narrowed with `targetItemFields()`. The
   alternative is to always require the list, which is safer but wordier.
4. **`Replace` without a preview on a relationship.** Proposed: throw. A confirmation modal is the
   softer option.
5. **Release.** Proposed: after Manabi has used 0.5.0, so its findings can still change this spec.

## 9. Spike first

1. Does writing through `rawState()` plus `getChildSchema($key)->fill()` render new items at once,
   with the item-schema caching in current Filament 5?
2. Do nested `Select` factories resolve relationship options on a template without a record?
3. Does each main provider (OpenAI, Anthropic, Gemini) accept an array of objects next to scalar
   fields, wrapped in metadata envelopes?
