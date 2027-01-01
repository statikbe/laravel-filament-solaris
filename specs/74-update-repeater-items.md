# 74 — Updating existing repeater items in place (0.8)

> **Status:** Merged, not released. Approved by Sten, 2027-01-01.
> **Context:** decision 2 of [66](66-repeater-target-fields.md) §8. Builder needs it too: translating content
> blocks keeps the structure and changes only the text.

---

## Goal

The AI changes items that are already in a repeater, without replacing them: records keep their id, and what
the AI doesn't change stays as it is.

```php
AiFormAction::make('fixWords')
    ->targetField('words')
    ->targetItems('words', RepeaterWrite::Update)
    ->prompt('Correct the spelling, and add an example sentence where there is none.')
    ->withPreview();                                      // optional
```

## Non-goals

- Deleting or reordering items.
- Builder blocks.
- Accepting single items in the preview: the repeater is ticked as a whole, as in spec 66.

## Design

### 1. The write mode

| `RepeaterWrite` | Existing items | New items |
|---|---|---|
| `Append` (default) | stay | added at the end |
| `Replace` | removed | take their place |
| `Update` | changed where the AI has a change | never |
| `UpdateAndAppend` | changed where the AI has a change | added at the end |

Set by the developer, not derived from the prompt: the schema has to say beforehand what the AI may answer.
With `Update` nothing is added, even if the prompt asks for it.

### 2. What the AI gets

- The items, numbered from 1, in the order of the form. Never item keys or record ids.
- Per item the fields it may change, and the other fields the user sees as read-only context. Otherwise
  `targetItemFields('words', ['example'])` would ask for an example without showing the word. What spec 66 keeps
  from the AI in a source repeater stays out here too: hidden fields, passwords and files.
- The options of a field in that item, when they differ from those of a new one.
- Untouched blank items are left out.
- Nested repeaters are numbered within their own item.

### 3. What the AI returns

Only the items it changes, each with its number and the changed fields.

| In the answer | Effect |
|---|---|
| an item is missing | it stays as it is |
| a field is left out | it keeps its value |
| a field is `null` | it is emptied; a required field and a list keep what they have |
| a number that doesn't exist, or comes twice | ignored; for a double one the first counts |
| no number, `UpdateAndAppend` | a new item, by the rules of `Append` |
| no number, `Update` | ignored |

- With [`strictSchema()`](73-strict-schema-and-provider-options.md) a field can't be left out. The AI is then
  asked to repeat the values it doesn't change, and `null` still means empty.
- Required, hidden, disabled and options are those of the item itself, not of a new one. A value that is no longer an
  option stays when the AI repeats it; an option of another item is ignored.
- In the preview chat each answer replaces the earlier one, and the prompt says so.
- A `->simple()` repeater has objects with a number and a value here, instead of plain values.
- A nested repeater follows the same mode, matched by number, unless `targetItems('words.examples', …)` sets
  another. `Replace` is refused there: the preview wouldn't show which records go.

### 4. Writing

- Numbers are turned into item keys when the answer comes in. Keys stay the same while the form is open, also
  when the user reorders items.
- Only values that differ are written, per field, as raw state on the item that is there. Nothing else of the
  item is touched.
- Written to the form as it is at that moment. With a preview it may have changed since:
  - an item that was deleted is skipped;
  - a field the user edited keeps the user's value.

  Both are counted and reported.
- A field that is hidden or disabled in that item is skipped, also when it isn't in others.
- `UpdateAndAppend`: new items follow `isAddable()` and `maxItems()`. Without room the changes are still made,
  and the user is told how many items didn't fit.
- `Update` on a repeater without items: the user is told so and the AI isn't called.
- Sanitizers run on changed values, by the same paths as in spec 66.

### 5. Preview and notifications

- A preview isn't required: nothing is saved until the user saves the form, and no record can be deleted.
- Without one, the overwrite confirmation counts the repeater as filled, as any other field.
- The preview shows each changed item with the old and the new value of its changed fields, then the new items,
  then "N items stay the same".
- In the preview chat each turn starts from the items as they were at the first turn, so the numbers keep their
  meaning and the answer replaces the earlier one.
- The notification says how many items were changed, and how many were added or skipped if there are any. An
  answer without changes says that there was nothing to change.

### 6. The factory answers for itself

General code doesn't ask which class a factory is (Sten, 2027-01-01). These methods are on the base
`ComponentFactory`, each with a default that fits a plain field, so custom factories keep working. Like
`toAttachments()` and `readState()` they are not in the contract.

| Method | Default | Replaces a check for |
|---|---|---|
| `toSourceContext($state)` | the state | a source field as the AI reads it |
| `toAiValue($state)` | the state | nothing yet: a value the AI may change, in the form it answers in, the reverse of `toFormValue()`. Rich text as HTML, options as their keys |
| `configure($targets, $path)` | nothing | settings for items and for fuzzy matching |
| `prepare($label, $hasPreview)` | `null` | no room, locked items, a schema closure that fails; returns the message for the user |
| `changesNothing($formValue)` | `false` | an answer without items |
| `mapValues($formValue, $path, $change)` | the value as a whole | sanitizing the fields of items |
| `writeState($formValue, $set)` | sets the state | items; returns a `WriteResult` with what was changed, added and skipped |
| `overwrites()` | `true` | the overwrite confirmation |
| `startingPoint()` | `null` | nothing yet: the numbered items, for the prompt and for the next turns of the chat |
| `readsRawState()` (static) | `false` | where an attachment field is read |

- `Contracts\WritesFieldState` of spec 66 goes; it was never released.
- One check on a class stays: a custom factory for a repeater has to extend `RepeaterFactory`, or saving could
  delete records.
- Not `toPromptContext()` for either: that one is for reading. It strips rich text, so correcting a typo would
  drop the bold, and it makes "Not set" of an empty field, which would break the "all source fields are empty"
  warning.
- A field with `targetSchema()` and a conversion has no reverse: the AI gets the form state. For another form,
  use `targetFactory()`.

### 7. Tests

- Save round trip on a relationship repeater: changed records keep their id, the others aren't touched, nothing
  is deleted; the same for a nested one.
- Each row of the table in §3, with and without strict mode.
- Preview open while the user edits a field, deletes an item and reorders; refine and then accept.
- `targetItemFields()`: the other fields are sent and can't be changed.
- `UpdateAndAppend` with and without room; `Update` with an item without a number.
- Tampered preview data: unknown keys and fields.
- On all CI combinations: Laravel 12 and 13, oldest and newest versions.

## Known limit

With `->generateUuidUsing(false)` items have numbers as keys. When the user deletes the last item while a preview is
open and adds another, that one gets the same key. A change to a field that is empty in both is then written to the new
item.
