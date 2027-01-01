# 66 — Repeater as a target field (first step towards Builder)

> **Status:** Merged, not released. Approved by Sten, 2027-01-01.
> Planned for 0.8, after [73](73-strict-schema-and-provider-options.md).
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
- Updating existing items in place. Its own spec, right after this one (§8.2); §3 and §4 leave room for it.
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

- Walk a **clean copy of the template**, through layout components: `getChildSchema()->getClone()` with its own
  state path, an empty constant state and `getRelatedModel()`. The template itself is one shared object that
  Filament changes while it builds the items: on it, `$get()` read an existing item and a relationship
  `Select` threw (§9). Not `getFlatFields()`: on a template it caches empty nested items (spec 47).
- Skip fields that are hidden, disabled or not dehydrated, and components without a factory. File
  fields are always skipped. A field named in `targetItemFields()` that is skipped throws instead.
- `->simple()` repeaters: the schema is an array of the single field's type.
- `maxItems()` goes in the schema and is enforced after the call as well: items that don't fit are dropped and
  the user is told how many. In `Append` mode the existing items count.
- Nested repeaters recurse through the same factory, to any depth. How well that works depends on the model:
  OpenAI left nested lists out without [`strictSchema()`](73-strict-schema-and-provider-options.md), and a small
  model can leave them empty even with it. A missing list makes an empty one, never a dropped item. The docs say so.
- Option closures that read sibling fields (`$get('type')`) see an empty item; `$get('../../title')` reads the
  parent form. Document it; `targetScope()` is the way out.

**A field without a factory: `targetSchema()`**

```php
->targetSchema(
    'words.location',
    fn ($schema) => $schema->object(['lat' => $schema->number()->required(), 'lng' => $schema->number()->required()])->required(),
    fn (array $value): array => [...$value, 'zoom' => 12],   // optional: what the component expects
)
```

- On any target field, by path: `location`, `words.location`, `words.examples.rating`, and a block's field later.
  It wins over the component's own factory. Not on a repeater itself: as one value it would replace the items.
- A field with one counts as supported, so it is filled by default.
- The preview shows the value as text, lists and objects as readable JSON. For more, write a factory.
- Per field, not for a whole item or block: then the labels, options, sanitizers and conversion of the other
  fields would be lost, and a field added to the form later would be missing.
- Inside, a ready-made factory with the two closures.

**A factory for one field: `targetFactory()`**

```php
->targetFactory('words.location', fn (Component $component) => new class($component) extends ComponentFactory { /* … */ })
->targetFactory('words.location', LocationFactory::class)
```

- For one action, when a schema isn't enough: your own preview, prompt text or way of writing. By the same paths
  as `targetSchema()`; setting both for one field throws.
- The existing `ComponentFactory` contract, no new interface. For a component you use in more places,
  `registerFactory()` stays the way.

### 2. Values

`toFormValue()` returns a plain list of items, each value passed through its child factory. It does
**not** assign item keys or merge.

An item with a value that cannot be converted keeps its other values, and the error is reported. An item with no
usable value is dropped. The user is told how many items had no room.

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
- `Append` drops an untouched blank item, as `defaultItems(1)` adds: one equal to a newly filled item. Never
  a `record-*` item.
- New items: first all keys (`generateUuid()`) in one state update, then per item `fill()` on its child schema,
  so field defaults apply, then the AI's values as raw state. Not through `fillPartially()`: that runs
  `formatStateUsing()` on values that are form state already.
- An answer without items changes nothing, also with `Replace`, and the user is told.
- The checks hold for every action that fills target fields, so for `DictationFieldAction` too.
- The repeater is the one seen from the action: in an item, that of the same item.
- `isAddable()` and `isDeletable()` are respected. Without room the user is told so and the AI isn't called.
- Merging happens at **write time**, against the form as it is then. Merging when the preview is
  stored would lose edits, and append twice after a refinement.

*(Changed in [74](74-update-repeater-items.md) §6: a method on the base `ComponentFactory` instead of this interface.)*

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

- The preview shows **what will change**, not the whole repeater. `Append`: the new items, and how many existing
  ones stay. `Replace`: the new items, and the existing ones that will go, saved records named as such.
- `toPreviewDisplay()` renders a table, one row per item, using the child fields' labels; a nested
  repeater is a list inside its row. Child
  displays are escaped, also when a child factory returns HTML.
- Refinement works unchanged: the AI returns the full list again and the preview is replaced.
- `selectableFields()` ticks the repeater as a whole. Ticking single items is a follow-up.
- `solarisPreviewData` can be changed by the client. On accept, take the write mode and the item
  fields from the action's config, drop unknown item fields, and reject client-supplied item keys.

### 5. Sanitizers, metadata, source

- `sanitizeField('words.text', …)` runs per item: the same paths as the other settings, without a `*`. A field
  without its own takes that of its repeater, then `sanitize()`, so a repeater does not open a gap in the XSS
  protection.
- `fieldMetadata()` and `annotateFields()` cover the repeater as a whole. The annotation decorator
  already handles item templates, so per-item metadata can follow later.
- `toPromptContext()` gives the items as a compact list with labels, without item keys or record ids.
  This also makes a repeater usable as a source field: every field the user sees, also those the AI can't fill.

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

- **Reusable as is:** the template walk, item writing, `WritesFieldState`, preview rows and sanitizer
  paths. The first two are in a shared concern (`Factories\Concerns\FillsItems`), not in
  `RepeaterFactory`.
- **New:** a schema per block type. That means `anyOf`, whose support differs per provider, or one
  object with a `type` enum and nullable fields. Needs a spike per provider.
- **Different use case:** translating content blocks must keep the structure and change only the
  text. That is an update in place, so it needs matching by key (§8.2) first.

## 8. Decisions (Sten, 2027-01-01)

1. **Default write mode:** `Append`.
2. **Update in place:** a separate spec after this one. Nothing lasting is needed for it: keys are not saved
   (only `record-{id}` comes back), but they stay the same while the form is open. The AI gets the items
   numbered, and an item it doesn't return stays as it is.
3. **Default item fields:** every supported field, narrowed with `targetItemFields()`.
4. **`Replace` without a preview on a relationship:** throws.
5. **Nested repeaters are in,** with a warning in the docs that they depend on the model. Builder blocks will
   need them too.
6. **Fields without a factory:** `targetSchema()` and `targetFactory()`, per field.
7. **Release:** 0.8.

## 9. Spike (2027-01-01, Filament 5.12.5)

1. **New items render at once,** get their defaults and save without touching `record-*` records; the order column
   and nested relationship repeaters are right. 100 items took 29 ms in one update, 286 ms one by one. A plain
   `$set()` deleted the existing records on save.
2. **The template works as a clean copy only** (§1).
3. **An array of objects works** beside scalar fields and in metadata envelopes, on Anthropic, OpenAI and Gemini
   (through OpenRouter), on the cheapest model of each. So do nested lists and `maxItems` on Anthropic and Gemini.
   OpenAI needs strict mode for both, and then its default model fills the nested lists; its cheapest one
   returns them empty.
