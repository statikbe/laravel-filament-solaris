# 68 — Extract records, uploads in `AiGenerator`, publish tag (0.5.2)

> **Status:** Released in 0.5.2 (2026-12-31). Decisions in §6.
> **Context:** findings 2, 3 and 11 of [67](67-findings-from-manabi.md). Additive, no breaking
> changes, meant for 0.5.2.

---

## 1. The problem

**The count.** A run without source rows always gets "Generate N records." in its prompt
(`BatchPromptBuilder::fromScratch()`), and N is 1 unless a count is set. That is right for inventing
seed data and wrong for reading a photo, PDF or pasted text, where only the source knows how many
records there are.

- Our own example "import a PDF of products" (`ai-generate-action.md`) sets no count, so it sends
  "Generate 1 records."
- In Manabi, Claude Haiku 5.5 returned 1 word on 3 of 6 photos. Opus 5.6 and Sonnet 5.6 read all 60
  words, but only because the app's prompt said to ignore the number.
- Nothing fails: the run completes with too few records.

**Uploads.** The actions turn an `UploadedFile` into the right laravel/ai file. `AiGenerator` accepts
only laravel/ai files, so apps call `Image::fromUpload($file)` themselves. That trusts the type the
browser sent, which is `application/octet-stream` for a Livewire upload, and Anthropic refuses it.

**The publish tag.** The docs say `vendor:publish --tag=ai-migrations`. laravel/ai publishes its
migrations without a tag, so the command does nothing.

## 2. `Rows::extract()`

```php
AiGenerator::make()
    ->prompt('Read every word in the first column of this worksheet.')
    ->attachments([$photo])
    ->forModel(DictationWord::class)->only(['text', 'answer'])
    ->inputRows(Rows::extract()->userInput($userInput))
    ->resultsTo(Handle::bulk(AddWords::class))
    ->stageQueued();
```

`Rows::generate($count)` invents a known number of records, `Rows::extract()` reads an unknown number
from the input. A separate method, because the prompt should differ in more than the number:

```
## Instructions
Return one entry in `records` for every record found in the input, in the order they appear.
Do not add records that are not in the input. Return an empty `records` array when there are none.
For any input you cannot process, add an entry to `failed` with …
```

The `failed` line stays as it is today.

- New class `Generation\ExtractedRows extends Rows`, without a count.
- `BatchPromptBuilder::fromExtraction()` next to `fromScratch()`. Both share the user context and the
  `failed` text.
- Both kinds have no source rows, so `sourceRows()` stays `null` and the inline, queued and staged
  from-scratch paths are reused. The three calls to `fromScratch()` go through one method that picks
  the builder.
- **Stored runs:** a new `StagedRunConfig::ROWS_EXTRACT` mode, not a nullable `recordCount`. Runs
  staged by 0.5.1 keep their `scratch` mode. Every `match` and comparison on `ROWS_SCRATCH` in
  `AiGenerator` needs the new case (rows per call on a refine, storing, rebuilding).
- The run's `total` is already `null` until the model answers.
- `Update::records()` with `Rows::extract()` is refused, as with `Rows::generate()`.
- **The `_index` field:** the from-scratch schema describes it as "the _index field from the input
  record", but there is no input record. For extract it reads "Position of this record in `records`,
  starting at 0". `generate()` keeps its text in this release.

### Nothing found, or no usable answer

Checked on 0.5.1 with an answer of `records: []`: `stageQueued()` says "Your review is ready: 0 rows
to review" and `stageInline()` stages an empty review. An answer cut off at the token limit looks the
same: laravel/ai cannot decode the JSON and returns `[]`, and `BatchResponse::fromArray()` reads a
missing `records` as an empty list. Long extractions run into this first.

So the two are told apart, on every run without source rows (`extract()` and `generate()`):

| Answer | Outcome |
|---|---|
| `records: []`, nothing in `failed` | `Completed` with 0 rows, and a neutral "No records were found" |
| only `failed` entries ("photo too blurry") | as today: a staged run opens its review, so the reasons are seen |
| no `records` key and nothing in `failed` | fails: `AI response error: the answer has no records` |
| stopped at the token limit (`FinishReason::Length` on the last step), whatever it holds | fails: `AI response error: the answer was cut off at the token limit` |

- `records` becomes `required()` in the schema of these runs; today a model may leave it out.
- Neither failure is retried, like the other `AI response error`s. A staged run then ends `Failed`,
  as it does today when every row failed with an error.
- An empty staged run becomes `Completed` in `stageInline()` and `FinalizeRun`: no review opens, no
  "ready for review" is sent, and `SolarisBatchCompleted` is dispatched. Completion handlers do not
  run, as nothing was approved. `AiGenerateAction` must check the status before it opens a review.
- `NotifyOnBatchCompletion` and `NotifyOnStagedRun` show the new message, in every language file.
- Runs with source rows keep reading a missing `records` as empty.
- **Empty source (found while building this):** `runQueued()` and `stageQueued()` with no source rows
  never finished, as `QueuedRunner::dispatch()` had no job to finalise the run. They now end
  `Completed` at once, and so does `stageInline()`, which used to open an empty review.

## 3. `AiGenerateAction::extract()`

```php
AiGenerateAction::make('importPriceList')
    ->forModel(Product::class)
    ->prompt('Extract every product (name, sku, price) from the attached PDF.')
    ->attachmentField('price_list')
    ->extract()
    ->queued()
    ->createRecords();
```

- `extract(bool|Closure $condition = true)`.
- Throws together with `->count()`, `->sourceRecords()` or `->outputSchema()` (a single call has no
  records).
- Queueing a class handler without source rows stays refused here; that is finding 4, for 0.6.

## 4. Uploads in `AiGenerator`

`attachments()` accepts `array<File|UploadedFile>`, as the actions do. So does the per-row
`->attachments(fn ($row) => …)` closure of `onePerCall()`.

- Move `FileUploadFactory::attachmentFromUpload()` and `resolveAttachmentType()` to
  `Support\UploadedAttachment`, so the headless engine does not depend on a form factory. The factory
  methods stay and delegate.
- The type comes from the contents (`getMimeType()`), then the browser's type, then the extension,
  and `application/octet-stream` counts as unknown at each step. Today it counts as an answer, so the
  browser's type is never used: an unrecognised `.heic` is sent as an image with type
  `application/octet-stream`, the error from Manabi.
- A type found by extension also sets the MIME type that is sent, not only the class.
- An upload becomes base64 straight away, so it also works on the queue.

## 5. Docs and tests

**Docs**

- Replace the tag in `ai-form-action.md`, `ai-generate-action.md`, `configuration.md` and
  `UPGRADING.md` with `php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"`, and say
  that this also publishes laravel/ai's config and stubs when they don't exist yet.
- `ai-generator.md`: "Extract records" next to "Generate new records", and a note that
  `Create::records()` without `inputRows()` also asks for one record. `ai-generate-action.md`: use
  `->extract()` in the PDF example. `recipes.md`: a photo or PDF import.

**Tests**

- The prompt with `extract()` has no count, inline, queued and staged; `generate()` is unchanged.
- An extract run can be staged, stored, rebuilt, refined and approved. A stored 0.5.1 config with
  the `scratch` mode still rebuilds.
- The combinations of §3 that throw.
- Each row of the table in §2, for inline, queued, `stageInline()` and `stageQueued()`; a run with
  source rows is unchanged.
- `AiGenerateAction` with `->withPreview()` and an empty answer opens no review and shows the message.
- An upload with type `application/octet-stream` and JPEG contents is sent as `image/jpeg`; also for
  a PDF, for per-row files and on the queue. Use a plain `UploadedFile`: in tests, Livewire's
  `TemporaryUploadedFile` reports its stored type and never looks at the contents.
- Unrecognised contents fall back to the browser's type, then to the extension.
- A docs test: every `vendor:publish --tag=` in the docs exists.

**By hand, before the release:** the six Manabi photos with Haiku 5.5 and Sonnet 5.6, with the
"ignore the number" line removed from the app's prompt. All 60 words should come back with Sonnet;
Haiku shows whether the new instructions helped.

**Result (2026-12-31):** Haiku 5.5 and Sonnet 5.6 both read all 60 words, in order (one run each,
through Manabi's import service).

## 6. Decisions (Sten, 2026-12-30)

1. **Name:** `extract()` on both `Rows` and the action. Not a nullable count, which would hide that
   the instructions differ.
2. **Nothing found:** the run ends `Completed` with 0 rows and the user gets "No records were found";
   no review opens. Only when the answer really holds an empty list, see §2.
3. **Attachments without a count:** the default stays 1 and the docs are fixed. Switching to extract
   automatically would change prompts in a patch release.
