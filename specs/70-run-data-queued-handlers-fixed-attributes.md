# 70 — Run data, queued handlers and fixed attributes (0.7)

> **Status:** Implemented, not released (design approved by Sten, 2026-12-31). Decisions in §6.
> **Context:** findings 4, 5 and 6 of [67](67-findings-from-manabi.md). Labels and failure reasons
> (findings 8 and 10) get their own spec.

---

## 1. Why

An import often belongs to something: words to a list, tasks to a project. Today that link has no
good place.

- Manabi passes the word list's id as user input, so it ends up in the prompt.
- Its import can't be an `AiGenerateAction`: the action refuses to queue a handler without source
  rows, although `AiGenerator` can do it. So the app has its own action and service, and misses the
  action's unfinished-reviews step.
- A simple import under a parent needs a handler only to fill in a foreign key.

With this spec, Manabi's import becomes:

```php
AiGenerateAction::make('importWords')
    ->userInput(UserInput::make()->fields([FileUpload::make('photo')->storeFiles(false)->required()]))
    ->attachmentFromUserInput('photo')
    ->forModel(DictationWord::class)->only(['text', 'answer'])
    ->prompt('Read every printed word on the page.')
    ->extract()
    ->queued()
    ->withPreview()
    ->runData(fn (DictationWordList $record): array => ['word_list_id' => $record->id])
    ->handleUsing(AddReviewedDictationWords::class);
```

Its handler stays: it skips duplicates, numbers the words and queues their audio.

**Non-goals:** values per row, fixed values on `Update::records()`, create-or-update on a unique
field, showing either in the review. Nothing here blocks them.

## 2. Run data

Data for your own code. The AI never sees it.

```php
AiGenerator::make()->runData(['word_list_id' => $list->id])          // array
AiGenerateAction::make('…')->runData(fn ($record): array => […])     // array or closure, Filament DI + $userInput
```

- **Read it** from `RowResult::$runData`, `WrittenRecord::$runData` and `BatchSummary::$runData`, so in
  handlers, write hooks, completion handlers and the completion message. Also on a queue worker, and
  after a review.
- **Resolved once**, when the run starts, and stored with it. A refine or approve uses the stored
  value, never a new evaluation: on the review page there is no `$record`.
- **Plain values only:** strings, numbers, booleans, null and arrays of these. Anything else throws
  before the run starts, with the advice to pass a model's key.
- **Never** in a prompt, the prompt log, a usage event or the review. Prompt closures don't get it
  either, so it can't slip in.
- Stored readable in `meta.runData`, like the user input. The docs say: ids, no secrets.
- Not `context()`: that name is taken by the columns the AI does see.

## 3. Queue a handler without source rows

`AiGenerateAction` refuses `->queued()` with a handler and no `->sourceRecords()`. The rule becomes:

| Handler | `->queued()` | A closure that resolves to true |
|---|---|---|
| class (`ChunkHandler`) | allowed (was refused) | queues (was ignored, ran inline) |
| closure | refused, and the message says to use a class | ignored, runs inline (as now) |
| closure on `->forModel()`, with a `->reviewUsing()` configurator | allowed | ignored, runs inline (as now) |
| custom `->outputSchema()` single call | refused (as now) | ignored, runs inline (as now) |

The same with `->withPreview()`: the run is then prepared and approved on the queue. The configurator
row holds with and without a review: the configurator restores the handler on the worker. A closure flag
doesn't queue it, because the configurator may be there only for `canReview()`, and then the worker
would fail.

## 4. Fixed attributes

Values you set on every created record, such as a foreign key.

```php
->createRecords()->fixedAttributes(fn ($record): array => ['project_id' => $record->id])   // action
->resultsTo(Create::records()->fixedAttributes(['project_id' => $project->id]))            // AiGenerator
```

- **The AI is not asked for them.** Their columns are left out of the schema, also without `only()`,
  and also on a refine.
- **Your value wins** over anything the AI returns, and isn't sanitized.
- **Saved even when not `$fillable`:** Laravel would silently drop a foreign key otherwise. The AI's
  values keep going through `fill()`, so mass assignment protection stays for those.
- **Resolved once and stored**, like run data. An approve writes the stored values.
- **Checked before the AI call:** every key must be a column of the model's table, and a value can't be
  a closure or a model (pass its key).
- Needs `createRecords()` / `Create::records()`; the action throws with any other destination.
- A value the database refuses (a project deleted meanwhile) fails the row with `write error: …`, as
  other write errors do.

Not `recordAttributes()` or a name with "preset": the first doesn't say whose values they are, the
second already means ready-made prompts here.

## 5. How it is built, tests, docs

**Built on what is there**

- Both are stored in the run's config (`BatchRunConfig`, and so the encrypted `StagedRunConfig`).
  Jobs and reviews from 0.6 get an empty array.
- A refine or approve of a staged run takes them from the run, never from the generator it is called on
  or its configurator: a value worked out again could link the rows to another parent. When the config
  can't be read, run data comes from `meta.runData`. Fixed attributes are only in the encrypted config,
  so a run that has them (`meta.staging.fixed_attributes`) then stops the refine or approve with an
  error; the review has to be discarded.
- `stageInline()` with fixed attributes refuses a config that can't be stored, before the AI call.
- `RecordWriter` creates with `fill()` for the AI's values and `forceFill()` for the fixed ones, in one
  `save()`: the same model events as today.
- The schema leaves the columns out where `except()` is applied, in one place.

**Tests**

- Run data: inline, queued, staged and approved inline and on the queue, one call per row; in the
  handler, the hooks and the summary; absent from the prompt, the refine prompt, the log and the events;
  a changed `$record` between staging and approve doesn't change it; refused value types.
- Queued handler: every cell of §3, with and without a review.
- Fixed attributes: not in the schema (create, refine, with and without `only()`), wins over the AI, not
  fillable, unknown column, wrong destination, all the paths above, and a mutator and an enum cast.
- A 0.6 job and a 0.6 review still work.
- By hand: Manabi's import as in §1.

**Docs:** `ai-generate-action.md`, `ai-generator.md`, a recipe "Import under a parent record",
`security.md` (run data is readable in the database), UPGRADING for the changed closure row in §3.

## 6. Decisions (Sten, 2026-12-31)

1. **Names:** `runData()` and `fixedAttributes()`; fixed attributes in a basic version, to grow when more
   uses turn up.
2. **Run data in write hooks and the summary too**, not only in handlers.
3. **A closure `->queued()` with a class handler really queues** (§3), with a line in UPGRADING.
4. **Run data is readable in the database**, as user input is: ids, no secrets.
