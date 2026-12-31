# Recipes

[← Back to README](../README.md)

Self-contained snippets for the things you'll actually want to do. Each links to the full reference under [Documentation](../README.md#documentation).

## Summarize or rewrite text

```php
use Statikbe\FilamentSolaris\Prompts\Presets\SummaryPreset;

AiFormAction::make('summarize')
    ->sourceFields(['title', 'body'])
    ->targetField('summary')
    ->preset(SummaryPreset::make()->maxWords(100)->tone('professional'));
```

## Classify into a Select

The factory constrains the AI to the Select's actual options, so it can only return a valid key — even for relationship-backed selects.

```php
use Statikbe\FilamentSolaris\Prompts\Presets\ClassificationPreset;

AiFormAction::make('classify')
    ->sourceFields(['title', 'body'])
    ->targetField('category_id')
    ->targetScope('category_id', fn ($query) => $query->where('active', true))
    ->preset(ClassificationPreset::make()->context('tech blog'));
```

For Selects with hundreds of options the schema becomes free-text and the answer is matched back to a key — tunable, with a misclassification event. See [Option Matching](factories.md#option-matching).

## Translate a field

```php
use Statikbe\FilamentSolaris\Prompts\Presets\TranslationPreset;

AiFormAction::make('translate')
    ->sourceFields(['body'])
    ->targetField('body_nl')
    ->preset(TranslationPreset::make()->language('nl')->preserveFormatting());
```

## Fill several fields at once

One call writes a summary, picks a category, and extracts a set of tags — three different field types from a single response:

```php
AiFormAction::make('auto-fill')
    ->sourceFields(['title', 'body'])
    ->targetFields(['summary', 'category_id', 'tags'])
    ->prompt('Analyze the article. Summarize it, pick the best category, and suggest a few relevant tags.');
```

## Use a plain prompt (no preset)

For one-off jobs that don't warrant a preset, write the instruction inline — here, turning an article into a ready-to-post social blurb:

```php
AiFormAction::make('social-post')
    ->sourceFields(['title', 'body'])
    ->targetField('social_post')
    ->prompt('Write a short, upbeat social media post promoting this article. Max 280 characters, add 2-3 relevant hashtags.');
```

`->prompt()`, `->sourceFields()`, and `->targetFields()` also accept closures with Filament's dependency injection — reach for the current `$record` (and, in the prompt, the gathered `$sourceData`):

```php
AiFormAction::make('social-post')
    ->sourceFields(['title', 'body'])
    ->targetField('social_post')
    ->prompt(fn ($record) => "Write a social post promoting this article for a {$record->audience} audience.");
```

See [Closure Support](ai-form-action.md#closure-support) for the full injection list (`$record` is `null` on Create pages).

## Ask the user for guidance first

Open a modal before the AI runs and feed the answer into the prompt:

```php
use Statikbe\FilamentSolaris\Prompts\Presets\GenerationPreset;
use Statikbe\FilamentSolaris\Support\UserInput;

AiFormAction::make('generate')
    ->sourceFields(['title'])
    ->targetField('body')
    ->preset(GenerationPreset::make())
    ->userInput(
        UserInput::make()
            ->prompt('What should the AI write about?')
            ->placeholder('Describe the content you want...')
    );
```

Presets that ship their own default modal (e.g. `TranslationPreset`'s language picker) just need `->withDefaultUserInput()`. See [User Input](ai-form-action.md#user-input).

## Generate an image

```php
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Enums\ImageSize;

ImageGenerationAction::make('generate-cover')
    ->prompt('Generate a cover image for this article')
    ->sourceFields(['title', 'body'])
    ->targetField('cover_image')
    ->imageSize(ImageSize::Landscape)
    ->conversational();
```

Reference images (image-to-image / edits) and storage options are covered in [ImageGenerationAction](image-generation.md).

<div align="center">
  <img src="assets/preview-conversational-image.png" width="560" alt="A generated cover image shown in the Review AI Results modal, with a chat box to refine it">
</div>

The generated image lands in the preview modal, where the user can [refine it conversationally](#refine-conversationally) ("add logos of the AI providers in the background") before it's saved.

## Dictate into a field

Attach to any field via `->hintAction(...)` (or `->suffixAction(...)` on a TextInput). The transcript is written into the host field — no `->targetField()` needed.

```php
use Filament\Forms\Components\Textarea;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;

Textarea::make('notes')
    ->hintAction(
        DictationFieldAction::make()->lang('en')->append()
    );
```

Add a `->preset()` / `->prompt()` to pipe the transcript through the AI first (e.g. dictate rough notes → store a clean summary). See [Dictation](dictation.md).

<div align="center">
  <img src="assets/dictation-hint-action.png" width="480" alt="A 'Voice summary' dictation hint action above a textarea">
</div>

Clicking it opens a recording modal; on stop, the audio is transcribed and written into the field:

<div align="center">
  <img src="assets/dictation-modal-recording.png" width="480" alt="The Record Audio modal while recording, showing a pulsing mic and an elapsed timer">
</div>

It also works as a **RichEditor toolbar button** that inserts the transcript at the cursor — enable it per editor or globally (see [Dictation](dictation.md#toolbar-button-dictationricheditorplugin)):

```php
use Filament\Forms\Components\RichEditor;
use Statikbe\FilamentSolaris\RichEditor\DictationRichEditorPlugin;

RichEditor::make('body')->plugins([DictationRichEditorPlugin::make()]);
```

<div align="center">
  <img src="assets/dictation-toolbar.png" width="560" alt="A RichEditor toolbar with a dictate (microphone) button">
</div>

## Seed records from AI

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

AiGenerateAction::make('seed-categories')
    ->prompt('Generate realistic blog categories.')
    ->forModel(Category::class)
    ->count(20)
    ->createRecords();
```

Or hand the rows to your own code with `->handleUsing()`, or define the shape yourself with `->outputSchema()`. See [AiGenerateAction](ai-generate-action.md).

## Import records from a PDF or photo

```php
use Filament\Forms\Components\FileUpload;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\UserInput;

AiGenerateAction::make('import-price-list')
    ->userInput(UserInput::make()->fields([
        FileUpload::make('price_list')->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->required(),
    ]))
    ->attachmentFromUserInput('price_list')
    ->prompt('Read every product (name, sku, price) from the attached price list.')
    ->forModel(Product::class)
    ->only(['name', 'sku', 'price'])
    ->extract()       // as many records as the file holds
    ->createRecords()
    ->withPreview();  // check the rows before they are written
```

See [Extract records](ai-generator.md#extract-records).

## Import under a parent record

Tasks into a project, words into a list: read them from a PDF or photo and link each to the record of
the edit page you are on. The user checks the rows first, and the work runs on the queue.

```php
use Filament\Forms\Components\FileUpload;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\UserInput;

// In getHeaderActions() of EditProject
AiGenerateAction::make('importTasks')
    ->userInput(UserInput::make()->fields([
        FileUpload::make('file')->storeFiles(false)
            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->required(),
    ]))
    ->attachmentFromUserInput('file')
    ->prompt('Read every task from the attached file.')
    ->forModel(Task::class)
    ->only(['title', 'due_date'])
    ->extract()
    ->createRecords()
    ->fixedAttributes(fn (Project $record): array => ['project_id' => $record->getKey()])
    ->withPreview()
    ->queued();
```

On a relation manager or a relation page (`ManageRelatedRecords`), take the parent from the page:

```php
->fixedAttributes(fn ($livewire): array => ['project_id' => $livewire->getOwnerRecord()->getKey()])
```

The AI is not asked for `project_id`, and it is saved even when it is not fillable. A queued review
needs a queue worker and the plugin's [review pages](configuration.md#review-pages). See
[Fixed attributes](ai-generate-action.md#fixed-attributes--fixedattributes).

Use a handler with [`->runData()`](ai-generate-action.md#run-data--rundata) instead of
`->createRecords()` when there is more to do than setting the key, such as skipping duplicates or
numbering the rows. A class handler can [run on the queue](ai-generate-action.md#large-imports---queued) too.

## Enrich existing records

```php
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;

AiGenerateAction::make('enrich-articles')
    ->prompt('Write a concise SEO meta description: 150-160 chars, leads with the main topic.')
    ->forModel(Article::class)
    ->sourceRecords(fn ($livewire) => $livewire->getSelectedTableRecords())
    ->columnHint('meta_description', '150-160 chars, conversational, no clickbait')
    ->updateRecords();
```

Rows are batched per AI call (`->batchSize()`, default 10), a failed row never fails the run, and one summary notification follows. Add `->queued()` for large runs, or `->withPreview()` to [review the rows before they are written](ai-generate-action.md#review-before-writing). See [AiGenerateAction](ai-generate-action.md).

## Generate headless, outside Filament

```php
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;

AiGenerator::make()
    ->prompt('Write a concise SEO meta description: 150-160 chars.')
    ->forModel(Article::class)
    ->only(['meta_description'])
    ->inputRows(Rows::from(Article::query()->whereNull('meta_description'))->context(['title', 'body']))
    ->resultsTo(Update::records())
    ->runQueued(Queued::make());
```

Single calls return a `GenerationResult`; inline runs, handlers, retries and the headless review API are covered in [AiGenerator](ai-generator.md).

## Preview before applying

Let the user review the result in a modal and accept or cancel:

```php
AiFormAction::make('summarize')
    ->sourceFields(['title', 'body'])
    ->targetField('summary')
    ->prompt('Summarise the body.')
    ->withPreview();
```

**Requires** the `InteractsWithSolarisPreview` trait on the Livewire component hosting the form (it fails loud if missing). Full setup in [Preview](ai-form-action.md#preview).

## Refine conversationally

Turn the preview into a chat so the user can iterate ("shorter", "more formal") before accepting:

```php
AiFormAction::make('summarize')
    ->sourceFields(['title', 'body'])
    ->targetField('summary')
    ->preset(SummaryPreset::make())
    ->conversational();  // implies ->withPreview()
```

Requires `laravel/ai`'s conversation migrations and an authenticated user — see [Conversational Refinement](ai-form-action.md#conversational-refinement).

## Track usage & cost

Every AI call dispatches an event. Listen for it to meter tokens, enforce budgets, or build an audit trail — Solaris persists nothing itself:

```php
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;

class TrackAiUsage
{
    public function handle(SolarisResponseReceived $event): void
    {
        AiCall::create([
            'action_name'     => $event->actionName,
            'user_id'         => $event->user?->getAuthIdentifier(),
            'model'           => $event->model,
            'input_tokens'    => $event->usage->inputTokens,
            'output_tokens'   => $event->usage->outputTokens,
            'duration_ms'     => $event->durationMs,
        ]);
    }
}
```

Full payload, the failure event, and rate-limit handling: [Usage Tracking](usage-tracking.md).

## Putting it together

A complete resource form combining several actions:

```php
use Filament\Forms;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Schema;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Enums\ImageSize;
use Statikbe\FilamentSolaris\Prompts\Presets\ClassificationPreset;
use Statikbe\FilamentSolaris\Prompts\Presets\GenerationPreset;
use Statikbe\FilamentSolaris\Prompts\Presets\SummaryPreset;
use Statikbe\FilamentSolaris\Prompts\Presets\TranslationPreset;

public static function form(Schema $schema): Schema
{
    return $schema->components([
        Forms\Components\TextInput::make('title')->required(),

        Forms\Components\RichEditor::make('body')->required(),

        Forms\Components\Textarea::make('summary')
            ->hintAction(
                // Voice-to-summary: transcribe audio, run through AI
                DictationFieldAction::make('voice-summary')
                    ->preset(SummaryPreset::make()->maxWords(100))
                    ->lang('en'),
            ),

        Forms\Components\Select::make('category_id')
            ->relationship('category', 'name'),

        Forms\Components\TagsInput::make('tags'),

        Actions::make([
            AiFormAction::make('summarize')
                ->sourceFields(['title', 'body'])
                ->targetField('summary')
                ->preset(SummaryPreset::make()->maxWords(100)->tone('professional')),

            AiFormAction::make('classify')
                ->sourceFields(['title', 'body'])
                ->targetField('category_id')
                ->preset(ClassificationPreset::make())
                ->provider('openai', 'gpt-4o-mini'),   // cheaper model for a simple job

            AiFormAction::make('auto-fill')
                ->sourceFields(['title', 'body'])
                ->targetFields(['summary', 'category_id', 'tags'])
                ->prompt('Summarize, pick the best category, and suggest a few relevant tags.'),

            AiFormAction::make('translate')
                ->sourceFields(['body'])
                ->targetField('body_nl')
                ->preset(TranslationPreset::make()->language('nl')->preserveFormatting()),

            ImageGenerationAction::make('generate-cover')
                ->prompt('Generate a cover image for this article')
                ->sourceFields(['title', 'body'])
                ->targetField('cover_image')
                ->imageSize(ImageSize::Landscape),
        ]),

        Forms\Components\SpatieMediaLibraryFileUpload::make('cover_image')
            ->collection('cover')->disk('public')->image(),
    ]);
}
```

The form above, rendered with its Solaris action buttons, the "Voice summary" dictation hint, and the RichEditor dictate button:

<div align="center">
  <img src="assets/form-with-solaris-actions.png" width="760" alt="A Create Article form with Solaris action buttons (Create summary, Classify, Auto fill, Translate, Generate cover), a RichEditor dictate button, and a Voice summary hint">
</div>
