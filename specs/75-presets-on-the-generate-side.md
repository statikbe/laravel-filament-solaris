# 75 — Presets on the generate side (0.8)

> **Status:** Merged, not released. Approved by Sten, 2027-01-01.
> **Context:** parity port 2 of spec [35](35-aigenerateaction-parity-and-plausibility-review.md), and the last part of
> [39](39-conversational-preview-exploration.md) that is planned. Reopening an earlier chat moves to "Later".

---

## Goal

`->preset()` on `AiGenerateAction` and on `AiGenerator`, with the same presets as on forms.

```php
AiGenerateAction::make('summarize')
    ->forModel(Article::class)->only(['summary'])
    ->sourceRecords(fn () => Article::whereNull('summary')->get())
    ->preset(SummaryPreset::make()->maxWords(60)->tone('professional'))
    ->updateRecords();

AiGenerator::make()->preset(ClassificationPreset::make()->context('tech blog'))->…   // in a command or a job
```

## Non-goals

- `->promptBuilder()` on the generate side: a prompt builder makes the whole prompt, rows included, and here the
  engine does that. A preset only gives the instruction.
- Presets for generating images.
- New presets.

## Design

### 1. The prompt

- The preset's Blade view is rendered without source data, factories, record and user input. The engine adds the
  records, the user input and the answer rules, as for `->prompt()`, so nothing is in the prompt twice.
- Works for source rows, `->count()`, `->extract()`, one call per row, and a single call with `->outputSchema()`.
- **More records in one call:** the engine adds "Apply this to each record separately." after the instruction.
  "At most 60 words" could be read as the total otherwise. Not for one call per row, nor for a single call.
- Rendered once, when the run starts. Queued jobs and every turn of a review get that text, also when the preset
  says something else by then. A preset that can't be rendered fails before a run exists. So closures on a preset (`->context(fn () => …)`) are evaluated at the start and not stored.
- The last of `->prompt()` and `->preset()` wins, as on forms.
- **No language line by default.** On forms a preset adds "Respond in Dutch" from the app's locale. Records would then
  depend on who clicks the button. Set it on the preset: `->language()` on `SummaryPreset` and `TranslationPreset`.
- **Your own presets** work as well, when their view doesn't need `$sourceData` or `$factories`: those are empty here.

### 2. Provider, timeout and options

| | Order |
|---|---|
| Provider and model | action or generator, preset, config `preset_providers`, default |
| Timeout | action or generator, config `preset_providers`, default |
| Temperature, tokens, steps, top P, strict schema | action or generator, preset, config `preset_providers`, default |

The same as on forms. They are resolved when the run starts, so a queued job gets the settings of the panel it was
started from.

### 3. A prompt builder answers for itself

`HasPromptPipeline` asks `instanceof Preset` three times, for the provider, the timeout and the options. Instead, the
`PromptBuilder` contract gets one method:

```php
/** What this prompt wants for its AI call; null for what it leaves open. */
public function callSettings(): PromptCallSettings;   // provider, model, timeout, options
```

- `AbstractPromptBuilder` returns empty settings. `Preset` returns its own, filled up from `preset_providers`.
- Both actions and `AiGenerator` use it the same way, without a check on the class.
- **Breaking, in 0.8:** a builder that implements `PromptBuilder` without extending `AbstractPromptBuilder` has to add
  the method. The example in `documentation/prompt-builders.md` does that, so it changes too. Goes in `UPGRADING.md`.

### 4. Default user input

`->withDefaultUserInput()` works on `AiGenerateAction` as well. It throws a `BadMethodCallException` today.

### 5. The language the user picks with `TranslationPreset`

With `->withDefaultUserInput()` the modal shows a language select, but the prompt still said "Translate into" the
language of `->language()`; the choice only came along as an extra instruction, and could contradict it. Now the
choice wins (`$userInput['language']`), on forms too, and `->language()` is the default. Without either it still throws.

### 6. Tests

- The prompt of every path in §1, with the records and the user input in it once.
- The line for each record: there with more records per call, absent with one per call and a single call.
- A queued run and a refine turn on the review page get the same instruction, also with a closure on the preset.
- The order of §2, for the action, the generator and the config, with the plugin's overrides.
- `prompt()` after `preset()` and the other way around.
- The existing form tests stay as they are: nothing changes for forms, except §5.
- On all CI combinations, and once with a real AI: summaries of more records in one call keep to their length.

### 7. Documentation

`presets.md`, `ai-generate-action.md` (the two places that say there are no presets), `ai-generator.md`,
`prompt-builders.md`, `UPGRADING.md`.
