# 67 — Findings from using 0.5.0 in Manabi

> **Status:** Findings (2026-12-30), input for 0.6 / 1.0. No decisions taken.
> **Use case:** a teacher uploads a photo of a printed word list; the words are read on the queue,
> reviewed on the review page and added to an existing list by a class handler.

## Bugs

1. **`shield:generate` crashes when `->reviews()` is on.** Filament Shield asks every page for its
   title; `ReviewRun::getTitle()` needs a run: "Typed property `$runId` must not be accessed before
   initialization". Apps that generate permissions while deploying fail to deploy.
   Workaround: exclude `ReviewRun` in Shield's `pages.exclude`. **Fixed in 0.5.1:** a general
   title when no run is loaded.
2. **"Generate N records." is always added to a from-scratch prompt**, also when the number is
   unknown (words in a photo, products in a PDF). Claude Haiku 5.5 followed it and returned 1 word
   on 3 of 6 photos; Opus 5.6 and Sonnet 5.6 obeyed a prompt line telling them to ignore it.
   Wanted: `Rows::extract()`, or a nullable count that leaves the line out.
3. **The docs name a publish tag that doesn't exist:** `--tag=ai-migrations`. laravel/ai 1.7
   publishes its migrations without a tag, so nothing is published.

## Gaps

4. **`AiGenerateAction` can't queue a handler without source rows**, though `AiGenerator` can. The
   app had to write its own action and lost the unfinished-reviews step and the action's settings.
5. **No private context for a run.** The handler needs the parent id. `userInput()` is the only way
   to pass it, and that also puts the id in the prompt.
6. **No fixed attributes on `Create::records()`**, so child records need a custom handler.
7. **Files stay in the stored run config** until the run is pruned, also after approve or discard.
   Clear them when the run closes: smaller rows, and better for privacy.
8. **No labels for schema fields** on the review page when using `->schema()`; it shows field names.
9. **The review doesn't show the attachment.** The row window says "Generated from scratch: there is
   no source row", while the reviewer wants to compare the words with the photo.
10. **The failure notification gives no reason or next step**: "Preparing the review failed — 1 of 1
    rows could not be prepared" for a single photo.
11. **`attachments()` on `AiGenerator` takes no uploads**, unlike the actions. An app that calls
    laravel/ai's `Image::fromUpload()` itself sends a Livewire upload as `application/octet-stream`,
    which Anthropic refuses. Accept an `UploadedFile` and detect its type, as `FileUploadFactory` does.

## Went well

- Queued staging, review page, ownership, notification and approve worked without changes.
- `AiGenerator::fake()` covers the whole queued flow on the `sync` queue.
- Class handlers with `RowResult` were easy to test.
