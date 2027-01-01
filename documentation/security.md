# Security Considerations

[← Back to README](../README.md)

Solaris glues two untrusted boundaries together: **user-typed values flow into the prompt**, and **AI-generated output flows back into form fields.** Both deserve explicit handling — particularly when the form is public-facing, or when AI-populated values are later displayed to *other* users.

## Treat AI output as untrusted user input

Anything the AI writes back is, for security purposes, user-generated content. The user typing source values can steer what comes out — current LLMs are not reliably resistant to prompt-injection, and no input-side mitigation Solaris ships will change that. The real defense lives at the **render layer**, in the templates that display AI-populated values.

**Always-safe rendering** (Blade auto-escapes):

```blade
{{ $post->summary }}  {{-- safe, escaped --}}
```

**Unsafe unless you sanitize first**:

```blade
{!! $post->summary !!}  {{-- raw — only OK if you trust the source 100% --}}
```

The same rule applies to **Mail templates, PDF templates, exported JSON, webhook payloads, and any other place that's not Blade auto-escaping**. If your app routes an AI-populated value through `{!! !!}`, an HTML email body, a PDF library, an SMS, or a CSV export, that path must be sanitized at render time.

## Field-type guidance

| Filament component | AI-injection risk on form display | Notes |
|---|---|---|
| `TextInput` / `Textarea` / `MarkdownEditor` / `CodeEditor` | Low **on the form itself** (Blade escapes), high if value is rendered as raw HTML elsewhere | The form is safe; downstream rendering is your responsibility. |
| `RichEditor` | Low — Filament sanitizes RichEditor output via TipTap on render | Safer field type when AI output may contain markup. |
| `Select` / `Radio` / `CheckboxList` / `Toggle` | None | The factory constrains the AI to a fixed enum of allowed values — the output is structurally bounded. |
| `FileUpload` (image generation) | None — binary content with a verified MIME | The image is stored as a Livewire temporary upload; no text-injection vector. |

If you have a free-text field whose value will be rendered as HTML elsewhere, prefer `RichEditor` for that field, or use the sanitization hook below.

## Sanitization hook

Each `AiFormAction` accepts an optional sanitizer that runs on every AI string value before it's written to form state. It takes a `Sanitizer` instance, a `Closure(string): string`, or an array of them (run in order as a pipeline). Only string values reach a sanitizer; arrays, numbers and booleans pass through untouched.

Solaris ships `StripTagsSanitizer`, `TrimSanitizer` and `HtmlPurifierSanitizer` in `Statikbe\FilamentSolaris\Sanitizers` (the last one uses [`mews/purifier`](https://github.com/mewebstudio/Purifier), an optional dependency you install yourself, or a `purify` closure you pass to its constructor):

```php
use Statikbe\FilamentSolaris\Sanitizers\HtmlPurifierSanitizer;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Sanitizers\TrimSanitizer;

AiFormAction::make('summarize')
    ->targetFields(['summary', 'body_html'])
    ->prompt('…')
    ->sanitize(new HtmlPurifierSanitizer);
```

For different sanitization per field, use `sanitizeField()` to override the per-action sanitizer for that field:

```php
use Mews\Purifier\Facades\Purifier;

AiFormAction::make('fill')
    ->targetFields(['plain_summary', 'rich_body'])
    ->prompt('…')
    ->sanitizeField('plain_summary', [new TrimSanitizer, new StripTagsSanitizer])
    ->sanitizeField('rich_body', fn (string $value): string => Purifier::clean($value));
```

Sanitizers run **after** the factory's `toFormValue()` but **before** the value is written. If a sanitizer throws, the value routes to "failed fields" (same as a `toFormValue()` failure) and the exception is `report()`'d so your exception tracker picks it up.

The same `->sanitize()` / `->sanitizeField()` setters exist on `AiGenerateAction` and the headless [`AiGenerator`](ai-generator.md#schemas-from-a-model-and-sanitizers), where they clean every generated record before it is written (`Create` / `Update`), handed to a handler, staged for review, or saved from a hand edit in the review. A closure sanitizer cannot travel to a queue worker: queued runs need `Sanitizer` classes (or a [`reviewUsing()` configurator](ai-generator.md#configurators-reviewusing) that restores the closure).

No sanitizer is applied by default, because the right policy is application-specific. The hook is here so you can plug in HTML Purifier, `strip_tags`, your CSP rules, or whatever your security review demands.

## Paths in upload fields

The state of a Filament `FileUpload` comes from the browser. A changed request can hold the path of any file on the disk instead of an upload ([Filament › Authorizing existing file paths](https://filamentphp.com/docs/5.x/forms/file-upload#authorizing-existing-file-paths)). Solaris reads that file: it goes to the AI, and a review shows it.

**What Solaris protects.**

- **Upload fields in an action's modal** (`->userInput()`), nested ones included. Solaris turns on Filament's `preventFilePathTampering()`, also when you set it to `false`. A made-up path fails validation before any AI call. One exception: Filament does not validate a `Builder` block whose type you did not define, so check a block's type before your own code reads its files. A path the action's record already holds in the attribute of the same name is accepted. To preset another path, allow it:

  ```php
  FileUpload::make('template')->preventFilePathTampering(
      allowFilePathUsing: fn (string $file): bool => $file === 'templates/default.pdf',
  )
  ```

- **Files added in the preview chat.** Only uploads are sent.
- **`SpatieMediaLibraryFileUpload`.** On your own form (`attachmentField()`), Solaris reads uploads and media UUIDs from its state, never a path, also when the field is hidden or nested. It sends the media with that UUID without checking whose media it is. In an action's modal, a made-up path fails validation, as above.
- **`attachmentField()` without a form field.** When no field of the form holds that state, for example because a closure no longer returns the field, only uploads are sent.

**What stays your job.**

- **`attachmentField()`** reads a field of your own form, which can hold the path of an existing file. Add `->preventFilePathTampering()` to that field: Solaris then only sends a path that the record already holds in that attribute, or that `allowFilePathUsing` allows, and leaves out the others. This also counts while the field is hidden. If several fields share one state path, every protected one must allow the path. Without the protection, a changed request can send any file on the disk. If you pass `preventFilePathTampering()` a condition, don't base it on form state: a request can change that too.
- **Another field used as a path**, such as a `TextInput` bound with `attachmentFromUserInput()`, a `Hidden` bound with `attachmentField()`, or a path your own closure reads. Check the value yourself.
- **The disk.** Paths are read from the default filesystem disk (`->disk()` on an image action). Keep files that users must not read on another disk, and give the [review files](configuration.md#review-files) a private disk of their own.

## Files of a reviewed run

The reviewer of a run sees the files it was generated from. Put the [review disk](configuration.md#review-files) on private storage.

**What is stored, and until when.**

- Uploads are stored once per run, in `{directory}/{run id}` on that disk. Solaris does not encrypt them; use your disk's or server's encryption if you need it.
- The run's config, its queued jobs and laravel/ai's conversation hold the path of a stored upload, not its contents. A file your configurator restores is not stored by Solaris: laravel/ai keeps it as you give it.
- The folder is deleted when the review is approved (once writing ended, also when it failed) or discarded, when preparing it fails or finds nothing, or when the run is pruned. An abandoned review keeps its files until then.
- laravel/ai's conversations are not deleted. They keep their text and the path of a file that is gone.
- Files that are not uploads (your own disks, URLs, provider files) are not copied and never deleted.

**Who sees them.** Everyone who may review the run, including files you attach from your own disks. A remote file is shown as a link to its own URL. With [`canReview()`](ai-generator.md#who-may-review-canreview), don't attach a file that not every reviewer may read.

**Links.** A file is served through a signed link that only works for the user it was made for, while they are signed in and the run is awaiting review. It is valid for 30 to 60 minutes. Every request runs the review's own access check, tenant included. Only images (JPEG, PNG, GIF, WebP, AVIF), PDF and audio are shown in the browser; everything else, SVG and HTML included, downloads.

## Run data

[`->runData()`](ai-generate-action.md#run-data--rundata) is never sent to the AI, but it is not secret
storage. It is readable in the database: in `meta.runData` of a tracked, queued or reviewed run (until
the run is pruned) and in the payload of queued jobs. So is the value of
[`->fixedAttributes()`](ai-generate-action.md#fixed-attributes--fixedattributes) in a queued job's
payload. Put ids in them, no secrets.

## Failure log

The [failure log](configuration.md#failure-logging) holds error messages as they are, and a database error
can hold the values of a row. An inline run also logs the source rows that failed. With personal data, send
it to its own channel with a short retention, or turn it off.

## Source-field steering

If a `sourceFields()` entry is user-controlled (TextInput, Textarea, etc.), that user can influence what the AI outputs. This is by design — letting users steer AI is often the whole point — but if your form has multiple actors (e.g. a commenter triggers an action that affects a moderator's view), think about whether the actor of the source field is the same person reading the target.

## Scoping which users can trigger actions

Use Filament's standard `Action::visible()` / `Action::authorize()` and your policy classes to gate AI actions per-user:

```php
AiFormAction::make('rewrite-customer-message')
    ->visible(fn () => auth()->user()->can('moderate', $record))
    ->sourceFields(['body'])
    ->targetField('body_clean');
```

Multi-panel apps can gate AI globally per panel via the [plugin's visibility predicate](configuration.md#per-panel-configuration-plugin) (`FilamentSolarisPlugin::make()->visible(...)` or `->disabled()`).

## Auditing AI activity

The [Usage Tracking](usage-tracking.md) events (`SolarisResponseReceived` / `SolarisResponseFailed`) carry the action name, action class, authenticated user, and Livewire component. Listen for those if you need an audit trail of who triggered which AI call when. (Deliberately doesn't carry prompts/responses — see that section for why and how to log those separately.)
