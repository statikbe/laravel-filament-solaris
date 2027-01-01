# 73 — Strict schemas and provider options (0.8)

> **Status:** Merged, not released. Approved by Sten, 2027-01-01.
> **Context:** found in the spike for [66](66-repeater-target-fields.md). Built first: nested repeaters need it.

---

## 1. Why

- **A schema is only a hint for OpenAI.** laravel/ai sends `"strict": false` unless the agent class has its
  `#[Strict]` attribute, and ours has not. In the spike OpenAI left out a required nested list in every try, and
  ignored a maximum of 3 items. With strict on, it kept to both.
- **Provider settings can't be reached.** laravel/ai passes options such as reasoning effort on; Solaris has no
  way to give them.

## 2. Strict schemas

```php
->strictSchema()            // AiFormAction, AiGenerateAction, AiGenerator; bool or closure on the actions
```

- Default from `ai.default_strict_schema` (`false`) and the plugin, as the other generation options; a
  preset can set it too.
- Works for every path: single call, batches, queue, review turns, the preview chat.
- Has effect with OpenAI, Azure, xAI, Mistral, Groq, OpenRouter and OpenAI-compatible providers. Others don't
  enforce it (Anthropic and Gemini kept to the schema without it), but the rules on null below apply there too.

**Optional fields.** Strict mode accepts only required fields, and Solaris's own batch format and every
nullable column of `->forModel()` are optional. So with strict on, Solaris sends an optional field as
*required, may be null*, and **removes a null it gets back for it**. Your code sees what it sees today: a
field that isn't there.

- So on `->updateRecords()` the AI can't empty a nullable column in strict mode: null means "no answer" and
  the column keeps its value. The docs say so.
- **A comment in the review can empty a field:** that turn returns a row with all its fields, so null means empty.
  Only for a field the row has no value for does it still mean "no answer".
- A field you made `required()->nullable()` yourself keeps its null, and so does one inside an `anyOf`.
- **Updates with field metadata, also without strict mode:** there every field has to be answered as well, so null
  emptied a column the AI had nothing for. It keeps its value now.
- Nested objects and lists the same, and a field in a metadata envelope: there an empty value counts as well.

**Not on by default:** some models don't support it, and OpenAI refuses some schema keywords in it. Such a
refusal is an AI error like any other, in the failure log with its message.

## 3. Provider options

```php
->providerOptions(['openai' => ['reasoning' => ['effort' => 'low']]])
```

- **By provider**, so a failover never sends one provider's options to another. Keys are laravel/ai's
  driver names, or the connection's name for OpenAI-compatible ones; an unknown key throws.
- On the same three classes; a closure on the actions. Plain values only, as they go to the queue.
- Passed on as they are. laravel/ai merges them over its own request, so they can break it: the docs say so,
  and point to the setters that exist (`temperature()`, `maxTokens()`, …).

## 4. Approaches considered

| | For | Against |
|---|---|---|
| **`strictSchema()`, optional fields converted** (chosen) | Works with every schema | Null can't empty a column on update |
| An error when a field is optional | Simple | Rules out `forModel()` and batches: most of the package |
| Always strict | Nothing to set | Breaks models without support, and update runs |
| Strict only for repeaters | Small | Flat schemas gain from it too, and two rules to explain |

## 5. How it is built

- A `StrictSolarisAgent` and its conversational sibling with the attribute; one place picks the class. The
  fakes route them like the ones without.
- One class converts a schema to strict, and an answer back with the same schema. It runs around the field
  metadata envelopes, where every answer comes in.
- Both settings on `GenerationOptions`, so they follow the other options into the queue, the stored config of a
  review and the presets. Jobs and reviews from 0.7 read as "off" and "none".

## 6. Tests and docs

- Conversion there and back: optional, nullable, required and nullable, nested, lists, metadata envelopes, the
  batch format.
- An update run leaves a column alone on null, and empties it without strict.
- The request has `strict: true` on each path, and the options of the right provider only.
- By hand (done): the spike's five cases again on OpenAI, Anthropic and Gemini, and one `forModel()` batch on OpenAI.
- `configuration.md`, both action pages, `ai-generator.md`.

**Result of the check by hand:** all accepted in strict mode. OpenAI's default model filled nested lists in every
try with it and left them out in every try without; its smallest model returned them empty.
