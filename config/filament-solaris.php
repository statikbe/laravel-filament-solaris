<?php

// config for Statikbe/FilamentSolaris

use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Statikbe\FilamentSolaris\Factories\BooleanFactory;
use Statikbe\FilamentSolaris\Factories\CheckboxListFactory;
use Statikbe\FilamentSolaris\Factories\FileUploadFactory;
use Statikbe\FilamentSolaris\Factories\MarkdownFactory;
use Statikbe\FilamentSolaris\Factories\RadioFactory;
use Statikbe\FilamentSolaris\Factories\RepeaterFactory;
use Statikbe\FilamentSolaris\Factories\RichEditorFactory;
use Statikbe\FilamentSolaris\Factories\SelectFactory;
use Statikbe\FilamentSolaris\Factories\TagsFactory;
use Statikbe\FilamentSolaris\Factories\TextFactory;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;

return [

    /*
    |--------------------------------------------------------------------------
    | Factory Map
    |--------------------------------------------------------------------------
    |
    | Maps Filament component classes to their corresponding AI factory classes.
    | You can override or extend this mapping to support custom components.
    |
    */

    'factories' => [
        Select::class => SelectFactory::class,
        Radio::class => RadioFactory::class,
        CheckboxList::class => CheckboxListFactory::class,
        Toggle::class => BooleanFactory::class,
        Checkbox::class => BooleanFactory::class,
        TextInput::class => TextFactory::class,
        Textarea::class => TextFactory::class,
        RichEditor::class => RichEditorFactory::class,
        MarkdownEditor::class => MarkdownFactory::class,
        ToggleButtons::class => SelectFactory::class,
        TagsInput::class => TagsFactory::class,
        CodeEditor::class => TextFactory::class,
        BaseFileUpload::class => FileUploadFactory::class,
        Repeater::class => RepeaterFactory::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Max Options
    |--------------------------------------------------------------------------
    |
    | Threshold above which Select/CheckboxList factories switch from strict
    | enum schema to free-text schema with fuzzy matching.
    |
    */

    'max_options' => 100,

    /*
    |--------------------------------------------------------------------------
    | Option Matching
    |--------------------------------------------------------------------------
    |
    | When a Select/CheckboxList has more options than `max_options`, the schema
    | becomes free-text and the AI's answer is resolved back to an option key
    | through a priority chain ending in a Levenshtein fuzzy match. Fuzzy
    | matching can produce a wrong-but-plausible result, so it's tunable here:
    |
    | - `fuzzy`           — master on/off for the fuzzy fallback. Disable it for
    |                       high-stakes fields where a wrong match is worse than
    |                       no match (the value then falls through unmatched).
    | - `fuzzy_threshold` — max edit distance as a fraction of the longer string
    |                       (0.25 ≈ "up to a quarter of the characters differ").
    |                       Relative, so short labels need near-exact matches and
    |                       long labels tolerate proportionally more typos.
    | - `fuzzy_min_length`— labels/values shorter than this never fuzzy-match
    |                       (a 1-char edit on a 3-char word usually flips meaning,
    |                       e.g. "cat" → "car").
    |
    | Whenever an inexact match (substring or fuzzy) resolves, a
    | `SolarisOptionMatched` event fires so you can detect misclassification in
    | production. Per-field overrides: `->targetFuzzyMatching($field, false)` and
    | `->targetFuzzyThreshold($field, 0.15)` on the action.
    |
    */

    'option_matching' => [
        'fuzzy' => true,
        'fuzzy_threshold' => 0.25,
        'fuzzy_min_length' => 4,
    ],

    /*
    |--------------------------------------------------------------------------
    | Icons
    |--------------------------------------------------------------------------
    |
    | Override any icon the package renders, keyed by its SolarisIcon value
    | (the `solaris::` alias without the prefix). Values are an icon name
    | string or a BackedEnum such as \Filament\Support\Icons\Heroicon.
    | Anything not listed keeps its default.
    |
    | You can also use Filament's own alias system from a service provider:
    | FilamentIcon::register(['solaris::action.ai' => ...]). That wins over
    | this config. An icon set on one action (`->icon()`) wins over both.
    |
    | Run `php artisan solaris:icons` (or `--json`) to list every icon with
    | its default, current value and a description of where it appears.
    |
    */

    'icons' => [
        // 'action.ai' => \Filament\Support\Icons\Heroicon::OutlinedBolt,
        // 'review.tab.ready' => 'phosphor-check-circle',
    ],

    /*
    |--------------------------------------------------------------------------
    | Locale
    |--------------------------------------------------------------------------
    |
    | `supported` — locales available for the TranslatePreset language
    | selector. Fallback chain (first non-null wins):
    |   1. Runtime: FilamentSolaris::setLocales([...]) from a service provider.
    |   2. This config key.
    |   3. config('app.supported_locales').
    |   4. [config('app.locale')] (single-locale fallback).
    |
    | Accepts a flat array or a key-value array:
    |   ['en', 'nl', 'fr']                     — display names are resolved
    |                                             from the translation file
    |                                             or the intl extension.
    |   ['en' => 'English', 'nl' => 'Dutch']   — display names used as-is.
    |
    */

    'locale' => [
        'supported' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Tone
    |--------------------------------------------------------------------------
    |
    | The default tone used by presets such as Summarize and Generate.
    | Individual presets can override this via their tone() method.
    |
    */

    'default_tone' => 'neutral',

    /*
    |--------------------------------------------------------------------------
    | Prompt Logging
    |--------------------------------------------------------------------------
    |
    | When `enabled`, the composed prompt, JSON schema, and per-call Usage are
    | logged via Laravel's logger before/after each AI call. Useful for
    | debugging prompts during development. Should be disabled in production.
    |
    | `channel` lets you collect the prompt logs in a different log file.
    | Loggers can also be registered in service providers via
    | Statikbe\FilamentSolaris\Facades\FilamentSolaris::registerLogger().
    |
    */

    'prompt_logging' => [
        'enabled' => (bool) env('FILAMENT_SOLARIS_PROMPT_LOGGING', false),
        'channel' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Failure Logging
    |--------------------------------------------------------------------------
    |
    | When `enabled`, AiGenerateAction logs a failure manifest (identifier,
    | reason, and source row) whenever a batched run finishes with one or more
    | failed records — so failures are never silently dropped, independent of
    | which completion handlers are registered. Enabled by default (failures
    | are exceptional). `channel` routes the manifest to a dedicated log file.
    | A queued run logs one entry with the different errors when it ends.
    |
    */

    'failure_logging' => [
        'enabled' => (bool) env('FILAMENT_SOLARIS_FAILURE_LOGGING', true),
        'channel' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Batch Tracking
    |--------------------------------------------------------------------------
    |
    | When `enabled` (or per action via ->trackBatchRuns()), AiGenerateAction
    | records-loop runs persist a solaris_batch_runs row + their problems (failed
    | rows + discarded outputs) and fire SolarisBatchStarted/Completed events.
    | Default off so small in-request runs stay zero-overhead (queued runs always
    | track). Run the package migrations.
    |
    | When a run finishes, the `completion.handlers` (BatchCompletionHandler
    | classes, run in order) fire — inline or queued alike. `->onCompletion()`
    | overrides this list per action. The default notifies; `completion.notify`
    | toggles that built-in notification without replacing the handler list.
    |
    */

    'batch_tracking' => [
        'enabled' => (bool) env('FILAMENT_SOLARIS_BATCH_TRACKING', false),
        'database' => [
            'tables' => [
                'runs' => 'solaris_batch_runs',
                'problems' => 'solaris_batch_problems',
                'results' => 'solaris_batch_results',
                'staged_records' => 'solaris_staged_records', // rows awaiting review (withPreview)
            ],
            'pruning' => [
                'after_days' => null, // solaris:prune-batches retention; null = must pass --days
                'staged_after_days' => null, // prune Staged runs, and interrupted ones with review files, idle this long; null = never (or pass --staged-days)
                'chunk' => 500,
            ],
        ],
        'completion' => [
            'handlers' => [NotifyOnBatchCompletion::class],
            'notify' => true,
            'failure_report' => true,
        ],
        'review' => [
            'notify' => true, // tell the stager when a queued review is ready (or failed to prepare); independent of completion.notify
            'files' => [ // the uploads of a reviewed run, one copy per run
                'disk' => env('FILAMENT_SOLARIS_REVIEW_DISK', 'local'), // private, shared by web servers and workers
                'directory' => 'solaris-reviews',
            ],
        ],
        'queue' => [
            'name' => null, // queue for the batch, its jobs and the finalizer; null = app default
            'connection' => null, // queue connection; null = app default
            'throttle_window' => 1440, // minutes a throttled job may be retried (also the TTL of the re-run markers); stretched per run to cover its size
        ],
        'results' => [
            'summary_limit' => 100, // max collected results handed to the summary (completion handlers and the completion message)
        ],
        'retries' => [
            'max_wait' => 60, // seconds; upper bound for any single retry wait (backoff or Retry-After)
        ],
        'live_updates' => [
            'poll_interval' => '3s',
            'broadcast' => null, // null = auto (on when broadcasting.default !== 'null'); or true/false
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Defaults
    |--------------------------------------------------------------------------
    |
    | Defaults for text-generation AI calls. When a value is null, the
    | laravel/ai default (or the agent's PHP attribute / provider default
    | for the text-generation options) is used. Supports failover arrays for
    | provider:
    |   'openai'
    |   ['openai' => 'gpt-4o', 'anthropic' => 'claude-sonnet-4-5-20250514']
    |
    | Text-generation options (temperature, max_tokens, max_steps, top_p) can
    | be overridden per-action (->temperature(), ->maxTokens(), ->maxSteps(),
    | ->topP()) or per-preset (Preset::make()->temperature()).
    |
    | `default_strict_schema` makes OpenAI and others follow the response schema
    | instead of treating it as a hint (->strictSchema()). Not every model can.
    |
    */

    'ai' => [
        'default_provider' => null,
        'default_model' => null,
        'default_timeout' => null,
        'default_temperature' => null,
        'default_max_tokens' => null,
        'default_max_steps' => null,
        'default_top_p' => null,
        'default_strict_schema' => false, // the provider has to follow the response schema
    ],

    /*
    |--------------------------------------------------------------------------
    | Transcription Defaults
    |--------------------------------------------------------------------------
    |
    | Defaults for DictationFieldAction's transcription step. When null, the
    | laravel/ai default is used.
    |
    */

    'transcription' => [
        'default_provider' => null,
        'default_model' => null,
        'default_timeout' => null,
        'enable_rich_editor_toolbar_btn' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Image Generation Defaults
    |--------------------------------------------------------------------------
    |
    | Defaults for ImageGenerationAction. When a value is null, the laravel/ai
    | default is used. The disk and directory should match the FileUpload
    | component's configuration for the generated image to display correctly.
    |
    */

    'image_generation' => [
        'default_provider' => null,
        'default_model' => null,
        'default_timeout' => null,
        'default_size' => null,           // '1:1', '3:2', '2:3'
        'default_quality' => null,        // 'low', 'medium', 'high'
        'default_disk' => null,           // Storage disk (null = default filesystem disk)
        'default_directory' => 'ai-images',
        'default_visibility' => null,     // 'public' or null
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-Preset Provider Overrides
    |--------------------------------------------------------------------------
    |
    | Override provider/model/timeout and text-generation options for specific
    | preset classes. Key is the preset FQCN. Useful for routing cheap tasks
    | to cheaper models or tuning sampling per preset.
    |
    | Example:
    |   \Statikbe\FilamentSolaris\Prompts\Presets\ClassificationPreset::class => [
    |       'provider' => 'openai',
    |       'model' => 'gpt-4o-mini',
    |       'timeout' => 30,
    |       'temperature' => 0.0,
    |       'max_tokens' => 256,
    |       'max_steps' => 1,
    |       'top_p' => 1.0,
    |       'strict_schema' => true,
    |   ],
    |
    */

    'preset_providers' => [],

];
