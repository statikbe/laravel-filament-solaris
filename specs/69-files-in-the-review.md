# 69 — Files in the review (0.6)

> **Status:** Implemented, not released. Decisions in §9.
> **Context:** findings 7 and 9 of [67](67-findings-from-manabi.md). Builds on
> [59](59-review-generated-rows.md) and [60](60-review-page-and-queued-staging.md).

---

## 1. Why

A teacher imports words from a photo and reviews them, but the review doesn't show the photo. The
row window even says "Generated from scratch: there is no source row". And once the review is
closed, we still have the photo.

**Goals**

- The reviewer sees the files the run was generated from, next to the rows.
- We keep one copy of an upload, only while the run is being prepared, reviewed or written.

**Non-goals**

- Files per row (`onePerCall()->attachments()`). They stay as they are; §8 says how they fit later.
- Encrypting the files ourselves.
- `runQueued()` without a review: its files keep travelling in the job.
- Deleting laravel/ai's conversations. They keep their text.

**Must never happen:** deleting a file that belongs to the app, or showing a file to someone who may
not review the run.

## 2. Today

Checked on 0.5.2:

- An upload becomes base64 inside the run's encrypted config (`solaris_batch_runs.meta`,
  `review.config`). A 99 KB file takes 238 KB there, and it is loaded with the run every time.
- It is still there after a discard, and stays until the run is pruned. The config can't simply be
  dropped: a queued approve rebuilds the generator from it, and `canReview()` reads it on a closed run.
- A comment sent from the review page sends the file again. laravel/ai stores it with the message:
  the full contents, unencrypted, once per call. Its column is a `TEXT`, 64 KB on MySQL, so a normal
  photo fails there: error 1406, "Data too long", confirmed with 132 KB in the column.
  A review opened on 0.5.x moves its files to the disk before its next comment (section 7), so it
  doesn't fail there after the update either.
- A comment sent from the overlay does not send the file, so the AI corrects without seeing it.
- laravel/ai stores a file on a disk as its path and reads it when needed.

## 3. Approaches

| | For | Against |
|---|---|---|
| **A. Private disk, once per run (chosen)** | one copy; config, job and conversation hold only a path; closing deletes one folder | not encrypted by us; web servers and workers need the same disk |
| B. Own database table | encrypted, no shared disk | laravel/ai still stores full copies; the MySQL limit stays; large rows |
| C. Leave it in the config, strip it on close | least work | still slow to load, still a copy per comment, still the MySQL limit |

## 4. Storing

`stageInline()` and `stageQueued()` save every run-level file with contents of its own (uploads and
other `Base64*` files) before the first AI call:

```
{directory}/{run id}/{number}-{random}.{extension}
```

The file is replaced by its laravel/ai counterpart (`StoredImage`, `StoredDocument`, `StoredAudio`,
`StoredVideo`), keeping its display name. The config, the jobs, the AI calls and the conversation all
use that one.

- Files already on a disk, remote files and provider files stay as they are.
- `local-*` paths keep today's rules (a configurator has to restore them).
- A stored file doesn't carry its MIME type: laravel/ai asks the disk. So the extension follows the
  detected type, and the type is passed along when writing (S3 answers with the type it was given).
- Written with private visibility. The random part keeps names unguessable.
- If storing fails, the run ends `Failed` and the exception is thrown, as for any other staging
  error. What was already written is deleted.

```php
'review' => [
    'notify' => true,
    'files' => [
        'disk' => env('FILAMENT_SOLARIS_REVIEW_DISK', 'local'), // private, shared by web servers and workers
        'directory' => 'solaris-reviews',
    ],
],
```

`local` rather than the app's default disk: that one can be public. On several servers the app sets
a shared disk, such as S3.

## 5. Deleting

The folder is deleted as soon as the run no longer needs it:

| Moment | Where |
|---|---|
| Approved, once writing ended (also when it failed: a failed approve can't be retried) | `commit()`, `FinalizeRun` |
| Discarded | `discard()` |
| Preparing failed, or nothing was found | `stageInline()`, `stageQueued()`, `FinalizeRun` |
| The transaction around the staging rolled back | a rollback callback, set in `ReviewFiles::store()` |
| Pruned | `solaris:prune-batches` |

- One method on `SolarisBatchRun` does it. It deletes `{directory}/{run id}`, built from the run's id
  and never from a stored path, so changed data can't make it delete anything else. The disk and
  directory used are kept in the run's `meta`, as the settings may change in between.
- The files are then also taken out of the encrypted config, which stays readable. This cleans
  reviews that were opened on 0.5.x too, with the file still inside. Reviews already closed on 0.5.x
  keep it until the run is pruned.
- The files are deleted after a surrounding database transaction commits: rolled back, the run is in
  review again and still needs them. `$run->delete()` deletes them too.
- A failed delete is `report()`ed and never fails the approve or discard. Pruning tries again.
- The prune command deletes rows in bulk, so it deletes the folders of each chunk first. A run whose
  folder can't be deleted is kept, as only its `meta` says where the files are; the command warns.
- A rolled back staging leaves no run, so nothing would know of its folder. The callback deletes it
  only when the run, or its note of the folder, is really gone from the database.
- A killed process leaves its run `Processing`. `--staged-days` also prunes those that have review
  files and were idle that long. Runs stuck in `Staging` are not pruned: queued staging doesn't
  touch `updated_at` while it works, so an idle one can't be told from a busy one.
- An abandoned review keeps its files until `--staged-days` prunes it, like its rows. The docs should
  say that this now matters more.

After closing, laravel/ai's messages point to a file that is gone. That is fine: nothing continues a
closed review's conversation.

## 6. Showing

On a wide screen the files sit beside the table and stay in view while scrolling. On a narrow screen
they are above it, collapsed. The table keeps the full width when there are no files.

```
┌ All 11 │ Ready 11 │ Failed 0 │ … ──────────────────────────┐
┌───────────────────────────────┬─────────────────────────────┐
│ #  Text          Answer       │ Files (1)            [hide] │
│ 1  de mevrouw    mevrouw      │ ┌─────────────────────────┐ │
│ 2  trouwen       trouwen      │ │                         │ │
│ 3  blauw         blauw        │ │        (photo)          │ │
│ 4  de dolfijnen  dolfijnen    │ │                         │ │
│ …                             │ └─────────────────────────┘ │
│                               │ page.jpg    [open full size]│
└───────────────────────────────┴─────────────────────────────┘
```

The row window shows the same files under **Source** when there is no source row, instead of the
"there is no source row" text. With a source row, they come below its values.

| File | Shown as |
|---|---|
| JPEG, PNG, GIF, WebP, AVIF | the image, click for full size |
| PDF | the browser's viewer |
| audio | a player |
| anything else (HEIC, SVG, text, video, …) | name and a download link |
| remote file | name and a link, `http(s)` only |
| provider file | name only |
| missing from the disk | name, with "no longer available" |

The page and the overlay use the same Livewire component, so both get this. New texts in English,
Dutch and French; icons through `SolarisIcon`.

### The route

`filament-solaris/review-files/{run}/{index}`, inline or as a download.

- The review component makes the link after its own access check: signed and valid for 30 to
  60 minutes. It stays the same within each half hour, so the photo doesn't reload on every
  click. The signature covers the auth guard in use and the viewer: the link is bound to them.
- The controller checks the signature, then that the viewer is the user signed in on that guard, that
  the run is still `Staged`, and the review's own check (`ensureReviewer()`: `canReview()` and the
  tenant). The route belongs to no panel, so it sets the default guard and the run's tenant first,
  after `canAccessTenant()`. A copied link is useless to anyone else.
- A request from Livewire's `wire:navigate` gets a 404, as it would show the file as a page. The
  review's links, downloads included, never go through it.
- The row window limits the files' height and scrolls them, so the comment box and row buttons stay
  in view.
- `{index}` points into the encrypted config. A path never comes from the request or from plain `meta`.
- Only the types in the table above are sent inline. The rest is sent as a download, since an SVG or
  HTML file could run scripts. Headers: `nosniff`, `Cache-Control: private, no-store`, and a sandboxing
  `Content-Security-Policy` on everything but PDFs, whose viewer doesn't work in a sandbox.

## 7. Comments to the AI

- The files are sent with the first comment turn, also files a configurator restores (those the
  config could not store). Later turns continue the conversation, and
  laravel/ai adds the files again from its history, so sending them each time would only repeat them.
- A review opened on 0.5.x holds the contents in its config. Before the first call of a turn they are
  moved to the review disk and the config is saved with the paths, only while the run is still
  `Staged`. If storing fails, the turn fails before any AI call and the config stays as it was.
- Without a signed-in user there is no conversation, so every turn sends them.
- The overlay does the same as the page: `refine()` takes the files from the run's config, not from
  the generator it is called on. This changes spec 59's rule that an action's attachments aren't
  resent, so comments in the overlay use more tokens, and corrections are made with the photo in view.

- The history is limited to 50 messages, which is 25 calls: a large review can pass that. The files are
  then sent again once the message holding them has dropped out.

## 8. Tests, docs and later

**Tests**

- One file on the disk after staging, inline and queued; no base64 in the config, job or conversation.
- Deleted after each moment in §5; the app's own files never are. A failed delete doesn't break an
  approve. Closed runs can still be checked with `canReview()`.
- A run staged by 0.5.2, with the file in its config, still shows, refines, approves and gets cleaned.
- The route: other user, other guard, changed signature, expired link, closed run, unknown index,
  each file type, SVG and HTML as downloads.
- Files once per conversation, again after 50 messages; from the overlay too.
- By hand, in the tester app: photo and PDF, page and overlay, narrow screen, dark mode; and a comment
  on a photo review on MySQL.

**Fakes.** `AiGenerator::fake()` and `AiGenerateAction::fake()` point the review disk at a fake disk of
its own, unless the test already faked the configured one. Tests then write no real files, and the
app's other disks are left alone. In staged runs `assertCalledWithAttachments()` now gets `Stored*`
files instead of `Base64*`.

**Docs:** configuration (disk, shared disk, retention), security (what is stored where, for how long,
not encrypted), the review sections, testing, and UPGRADING for the two changes above. No migration.

**Later: files per row.** The same folder and route, with the files listed on the staged row. Nothing
here blocks that.

**Also found, for the form side of 39:** `AiFormAction`'s chat stores files sent with a message the
same way, so it has the same unencrypted copies and probably the same MySQL limit.

## 9. Decisions (Sten, 2026-12-31)

1. **Storage:** a private disk, one copy per run, without our own encryption.
2. **Place:** beside the table and in the row window.
3. **The app's own files:** files from the app's disks are shown too, to anyone who may review the run.
4. **Comments from the overlay:** the files are sent, as from the page, at the cost of extra tokens.

## 10. Found while building

Uploads that aren't stored (`->storeFiles(false)`, Livewire uploads) in an action's user input:

| Problem | Solved by |
|---|---|
| The upload objects can't be serialised, which broke the stored config (since 0.5). | What is stored has an empty array for each, at any depth. Closures in the same request get the objects. |
| A single upload (not `->multiple()`) was silently dropped as an attachment. | `FileUploadFactory` takes a lone `UploadedFile`. |
| Form prompts printed the upload's temporary path. | The prompts leave uploads out of the user input. They reach the AI as attachments. |
