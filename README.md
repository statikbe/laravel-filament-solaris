<img src="documentation/banner.png" width="800" alt="Laravel Filament Solaris">

# Laravel Filament Solaris

[![Latest Version on Packagist](https://img.shields.io/packagist/v/statikbe/laravel-filament-solaris.svg?style=flat-square)](https://packagist.org/packages/statikbe/laravel-filament-solaris)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/statikbe/laravel-filament-solaris/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/statikbe/laravel-filament-solaris/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/statikbe/laravel-filament-solaris/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/statikbe/laravel-filament-solaris/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/statikbe/laravel-filament-solaris.svg?style=flat-square)](https://packagist.org/packages/statikbe/laravel-filament-solaris)

AI actions for Filament v5 — drop a button on any form to summarize, classify, translate, generate, transcribe, or create images, with the result written straight back into your fields. Generate, import and enrich records in batches (inline or on the queue, with a review before anything is written), from a table action or headless from your own code. Powered by [laravel/ai](https://github.com/laravel/ai).

> “There are no answers, only choices.” ― Stanisław Lem, Solaris

## What you get

- **`AiFormAction`** — read source fields, send them to an AI provider, write a structured response back into one or more target fields. Filament component types are auto-detected (Select, Toggle, RichEditor, …) and the AI is constrained to a matching JSON schema, so a `Select` only ever gets a valid option.
- **`AiGenerateAction`** — generate structured data against a schema you control (custom or model-derived) and write it to records (seed, import, enrich selected rows) or hand it to your own code — no form required. Rows are batched per AI call, can run on the queue with progress, retries, completion notifications and a downloadable failure report. Set fixed values such as a parent's key on every record, and pass private data to your handlers.
- **`AiGenerator`** — the same engine, headless: call it from a controller, command, listener or job (single calls, record loops inline or queued, review and approve).
- **Review before writing** — [stage generated rows](documentation/ai-generate-action.md#review-before-writing) in a review table or on a review page: comment, let the AI revise, edit by hand, exclude, then approve or discard.
- **`ImageGenerationAction`** — generate (or edit/reskin) images and store them straight into a `FileUpload` / Spatie media field.
- **`DictationFieldAction`** — record audio, transcribe it, and drop the text into a field — optionally piped through the AI pipeline first. A **`RichEditor` toolbar button** variant inserts the transcript at the cursor.
- **Presets** for the common jobs (summary, classification, translation, generation) and a prompt API (inline string, Blade view, or custom builder) for everything else.
- **Extra input modal and attachments** to add extra user input to the prompt.
- **Preview & conversational refinement** — let users review and chat-refine the result before it touches the form, pick which fields to write, and see per-field metadata (evidence, confidence) beside each value.
- **Production-minded** — per-action/preset/panel provider config, usage-tracking events, retries and rate-limit handling, sanitizers and a security model for AI output, and test fakes on top of laravel/ai's own.

## Screenshots

**AI actions on a form.** Buttons next to the fields summarize, classify, auto-fill, translate or generate a cover image; the microphone dictates into a field.

<img src="documentation/assets/form-with-solaris-actions.png" width="760" alt="A Create Article form with Solaris action buttons (Create summary, Classify, Auto fill, Translate, Generate cover) and dictation buttons">

**Field metadata as hints.** After *Auto fill*, each filled field says whether the AI copied the value from the source (*Verbatim*) or inferred it (*Derived*).

<img src="documentation/assets/form-field-hints.jpg" width="760" alt="An article form after Auto fill: Summary, Category and Tags filled, each with a Derived hint">

**Review an import before anything is written.** A pasted contact list became one row per person. Every value shows its evidence badge; tabs count the ready, failed and *Needs attention* rows. Nothing is saved until you approve.

<img src="documentation/assets/review-page.jpg" width="760" alt="The review page of a user import: tabs with counts and a table of names and emails with Verbatim / Derived badges and two failed rows">

**One row at a time.** The row modal puts the source line next to the AI's values. Comment for the AI, exclude the row, step through with Previous / Next — or click *Edit* and fix a value yourself.

<p>
  <img src="documentation/assets/review-row-modal.jpg" width="49%" alt="The row modal: source line, proposed name and email marked Derived, comment box, Previous / Next">
  <img src="documentation/assets/review-row-edit.jpg" width="49%" alt="The row modal in edit mode: name and email inputs with Save changes and Cancel edit">
</p>

**Refine in conversation.** Preview a result and ask for changes in a chat before accepting it — here for a generated cover image.

<img src="documentation/assets/preview-conversational-image.png" width="560" alt="A generated cover image in the Review AI Results modal, with a chat box to refine it">

## Requirements

- PHP `^8.3`
- Laravel 12 (`^12.41`) or 13
- Filament `^5.12`
- [`laravel/ai`](https://github.com/laravel/ai) `^1.4.2` (configure at least one provider there first)

## Installation

```bash
composer require statikbe/laravel-filament-solaris
```

Publish the config file:

```bash
php artisan vendor:publish --tag="filament-solaris-config"
```

Optionally publish the views (prompt templates) and translations:

```bash
php artisan vendor:publish --tag="filament-solaris-views"
php artisan vendor:publish --tag="filament-solaris-translations"
```

### Tailwind CSS (required)

Solaris ships Blade views (preview modal, conversational refinement modal, dictation modal, loading state, etc.) that use Tailwind utility classes. Without telling Tailwind to scan the package's views, those classes are purged and the modals render unstyled.

Add a `@source` directive to your [Filament theme CSS](https://filamentphp.com/docs/5.x/styling/overview):

```css
/* e.g. in resources/css/filament/admin/theme.css */
@source "../../../../vendor/statikbe/laravel-filament-solaris/resources/views";
```

Then rebuild your Filament theme (`npm run build` or `php artisan filament:assets`). This is required for every consumer — not optional and not specific to any single action.

### Database and review pages

Batch runs, reviews and collected results are stored in the package's tables:

```bash
php artisan vendor:publish --tag="filament-solaris-migrations"
php artisan migrate
```

Turn on the Reviews index and review pages per panel with `FilamentSolarisPlugin::make()->reviews()`. See [Configuration](documentation/configuration.md).

## Quick Start

The smallest useful `AiFormAction` reads one field, asks the AI to rewrite it, and writes the result straight back into the *same* field — a one-click "improve writing" button, no preset, no second field:

```php
use Filament\Schemas\Components\Actions;
use Statikbe\FilamentSolaris\Actions\AiFormAction;

Actions::make([
    AiFormAction::make('improve-writing')
        ->sourceFields(['description'])
        ->targetField('description')
        ->prompt('Rewrite this text: fix grammar and spelling, tighten the phrasing, keep the meaning and tone.'),
]),
```

That's the whole loop: choose what to read, what to write, and how to instruct the AI. Here it's a one-line `->prompt()`; for the common jobs, [presets](documentation/presets.md) like `SummaryPreset`, `ClassificationPreset`, and `TranslationPreset` collapse the instruction into a tuned one-liner — and the AI is constrained to a schema that matches the target component, so a `Select` only ever receives a valid option. The [recipes](documentation/recipes.md) have one for each.

An import with a review: paste a list, let the AI turn each line into a user, check the result on the review page, then approve:

```php
use Filament\Forms\Components\Textarea;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\UserInput;

AiGenerateAction::make('importUsers')
    ->userInput(UserInput::make()->fields([
        Textarea::make('contacts')->label('Paste contacts, one per line')->required(),
    ]))
    ->sourceRecords(fn (array $userInput): array => collect(preg_split('/\R/', $userInput['contacts']))
        ->filter()->map(fn (string $line): array => ['line' => trim($line)])->values()->all())
    ->forModel(User::class)
    ->only(['name', 'email'])
    ->prompt('Each record is one line of a pasted contact list. Extract the person\'s name and email.')
    ->createRecords()
    ->fieldMetadata()   // Verbatim / Derived per field
    ->withPreview();    // review before writing
```

## Recipes

Copy-paste examples for the common jobs are in [Recipes](documentation/recipes.md): summarize or rewrite text, classify into a Select, translate, fill several fields at once, ask the user for guidance, generate an image, dictate, seed and enrich records, run headless, preview and refine, and track usage.

## Security

Solaris connects two untrusted boundaries: user-typed values flow into the prompt, and AI-generated output flows back into form fields. Treat AI output as user-generated content — it's safe on the form itself (Blade escapes, Selects are enum-bounded), but **any place you render it as raw HTML** (`{!! !!}`, mail, PDF, CSV, webhooks) must be sanitized at render time. A per-action `->sanitize()` / `->sanitizeField()` hook is provided, and actions can be gated per-user or per-panel.

Read the full threat model and field-by-field guidance in [Security Considerations](documentation/security.md) before shipping a public-facing form.

## Documentation

| Topic | What's inside |
|---|---|
| [Recipes](documentation/recipes.md) | Copy-paste examples for the common jobs |
| [AiFormAction API](documentation/ai-form-action.md) | Source/target fields, prompts, user input, locale, provider, timeout, tools, generation options, attachments, preview, conversational refinement |
| [AiGenerateAction](documentation/ai-generate-action.md) | Custom/model-derived schema, seeding, import and enrichment, handlers, queued runs, review before writing |
| [AiGenerator](documentation/ai-generator.md) | Headless generation from your own code: single calls, record loops inline or queued, handlers, retries, headless review, reusable generator subclasses |
| [Component Factories](documentation/factories.md) | Supported components, custom factories, option matching & fuzzy tuning |
| [Presets Reference](documentation/presets.md) | Summary / Classification / Translation / Generation + custom presets |
| [Prompt Builders](documentation/prompt-builders.md) | Inline, view, and custom prompt builders |
| [ImageGenerationAction](documentation/image-generation.md) | Sizes, quality, providers, storage, reference images |
| [Dictation](documentation/dictation.md) | Field action (transcription, AI chaining, providers) + RichEditor toolbar button (cursor insert) |
| [Usage Tracking](documentation/usage-tracking.md) | Events, metering, rate-limit handling & retry |
| [Security Considerations](documentation/security.md) | Threat model, render-layer guidance, sanitization hook |
| [Configuration](documentation/configuration.md) | All config keys, migrations, review pages + per-panel plugin |
| [Architecture](documentation/architecture.md) | Execution pipeline & class-hierarchy diagrams |
| [Testing](documentation/testing.md) | Per-action fakes, `AiGenerator::fake()` and assertions |
| [Upgrading](UPGRADING.md) | What to change when upgrading between versions |

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

- [Sten Govaerts](https://github.com/sten)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
