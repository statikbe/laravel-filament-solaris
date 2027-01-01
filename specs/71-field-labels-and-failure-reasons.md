# 71 — Field labels and failure reasons (0.7)

> **Status:** Implemented, not merged. Approved by Sten, 2027-01-01.
> **Context:** findings 8 and 10 of [67](67-findings-from-manabi.md). Ships in 0.7 with
> [70](70-run-data-queued-handlers-fixed-attributes.md).

---

## 1. Why

- The review turns field names into headings (`answer` → "Answer"). An app can't translate or reword them.
- A failed run says "Preparing the review failed — 1 of 1 rows could not be prepared": no reason, no
  next step. For a queued AI error the reason isn't in the log either, although another notification says
  "check logs".

**Goals:** the reviewer reads the app's own words; the user knows what went wrong and what to do; the
developer finds the real error in the log.

**Non-goals:** labels from a form or a Filament resource on the generate side, labels in the failure
report, a migration, raw exception messages in a notification.

## 2. Field labels

```php
AiGenerateAction::make('…')->fieldLabels(['text' => __('teacher.word'), 'answer' => __('teacher.answer')])
AiGenerator::make()->fieldLabels([…])
```

- Works with `->schema()` / `->outputSchema()` and `->forModel()`. On the action also a closure, with
  Filament's injection and `$userInput`.
- A field without a label keeps the current heading. A label for an unknown field is ignored, as with
  `columnHint()`.
- Used wherever the review shows a field name: table, row window (source row too, when it has the same
  key), edit form and its validation errors, "changed fields".
- The CSV / XLSX report keeps the real names.
- Never sent to the AI.
- Resolved once, when the run starts, and stored readable in `meta.staging.labels`: the reviewer sees the
  language of whoever started the run. Always escaped when shown.
- **`AiFormAction` doesn't change:** it already uses the label of the form component.

## 3. Failure reasons

### What the user sees

The notification of a failed or partly failed run gets a text below the title:

| Cause | Text (en) |
|---|---|
| Rate limit | Too many AI requests. Please wait a moment. |
| Provider overloaded | The AI service is currently overloaded. Please try again. |
| Timeout of the AI call or the job | The AI service took too long to answer. Please try again. |
| No connection | The AI service can't be reached. Please try again later. |
| Credits, API key | The AI service isn't available. Contact your administrator. |
| A reason written for people: `RowRejected`, or the AI's own for a row | as written, shortened when long |
| The AI skipped a row or left fields out | The AI didn't return a complete answer. Please try again. |
| Any other error | Something went wrong. Please try again, or contact your administrator. |
| Several of these in one run | Rows failed for different reasons. |

- Solaris's own technical reasons ("source type not allowed: App\Models\…") count as any other error: they are
  English only and can hold class names. They stay in the report.
- Same texts for a failed staging run, a queued or inline run, and a queued approve.
- Direct AI errors in the other text actions (`SolarisNotification::sendAiErrorNotification()`) use the
  same mapping, as their title; the general case keeps its own text there. Images and dictation keep their own texts for rate limit and the general
  case, and get the new ones for the rest.
- **Titles:** without source rows the counts go ("Preparing the review failed.", "The run failed.").
  "— check logs" goes from the partial failure title.
- A `completionMessage()` still replaces only the title.
- `BatchSummary::$failureReason` (`?string`) holds the text, for your own completion handlers.
- en, nl and fr.

### What the developer finds in the log

- **Queued runs: one entry per run with failures**, on the `failure_logging` channel and behind its switch,
  as inline runs have today: run id, action, counts, and per kind of error the exception class and its
  first raw message. Not one per row: an outage would flood the log.
- **An error without a text of its own** (the "any other error" row) is logged by class, inline and queued:
  `FilamentSolaris: no user-facing reason for {class}; the general text was shown.` with run id, action and
  raw message. Write errors, handler errors and Solaris's own reasons have no text by design, so only errors of the AI call count
  here.
- **Credits and API key errors always go through `report()`**, once per run, whatever `failure_logging`
  says: the user is told to contact an administrator, so someone has to know.

## 4. Approaches considered

| | For | Against |
|---|---|---|
| **`fieldLabels()`** (chosen) | Works for both schema kinds, stays out of the AI call | One more method |
| The schema's own `->title()` | Nothing new to learn | Sent to the AI; not for `forModel()` |
| Labels from the page's form | Automatic | The form is often of another record: wrong labels |
| **Save the kind of error on the run when it happens** (chosen) | Exact, no migration | A few keys in `meta` |
| Recognise it later from the stored message | Nothing to store | Breaks when a provider changes its wording |
| A column on the problems table | Kind per row | A migration, for a notification only |

## 5. How it is built

- One class maps a throwable to a kind, an enum; it follows `getPrevious()`, because `AiCaller` and
  `BatchGenerationException` wrap the original. The enum gives the translated text.
- `FailedRecord` carries the kind (also for a reason written for people, which `is_error` alone can't tell
  from Solaris's own) and the exception class; the sink writes the first of each kind to the run.
  Parallel jobs write at the same time, so the list in `meta.failure_reasons` is merged under a row
  lock, with at most 5 reasons of each kind.
- The reasons of the staging move to a key of their own on approve: a row that failed then and still does is
  looked up there, as staged rows don't store a kind.
- `FinalizeRun` and the inline runner work out `failureReason`, and log. An untracked inline run does it from
  memory.
- Runs and jobs from 0.6 have no kinds: they get the general text, without the "no user-facing reason" log.

## 6. Tests and docs

- **Labels:** every place in §2, both schema kinds, a closure, a missing and an unknown label, HTML in a
  label, absent from the prompt and schema, a run from 0.6.
- **Reasons:** every row of the table for inline, queued, staging and approve; wrapped exceptions; two kinds
  in one run; titles with and without source rows; no raw message in any notification; every text exists in
  en, nl and fr.
- **Log:** one entry for a run with many failures; the unknown class; credits reported once; nothing when
  `failure_logging` is off, except `report()`.
- **Docs:** `ai-generate-action.md`, `ai-generator.md`, `configuration.md` (failure logging now covers the
  queue), UPGRADING (changed titles and texts, for apps that published the translations or assert on them).
