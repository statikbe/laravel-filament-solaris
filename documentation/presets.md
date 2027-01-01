# Presets Reference

[← Back to README](../README.md)

Presets are reusable prompt builders for common AI tasks. Each preset renders its own Blade template with configurable parameters, and plugs into an action via `->preset(...)`.

## SummaryPreset

Generates a summary of the source content.

```php
SummaryPreset::make()
    ->maxWords(200)        // default: 200
    ->tone('professional') // a Tone enum or string; default: config('filament-solaris.default_tone')
    ->language('fr')       // overrides the action locale; a code ('fr') resolves to its name ('French')
```

## ClassificationPreset

Classifies content into the target field's options.

```php
ClassificationPreset::make()
    ->allowMultiple()           // allow selecting multiple categories (for CheckboxList targets)
    ->context('tech blog')      // additional context about the classification domain
```

## TranslationPreset

Translates source content into a target language.

```php
TranslationPreset::make()
    ->language('fr')                // required — target language; a code ('fr') resolves to its name ('French')
    ->preserveFormatting()          // default: true — preserve HTML/Markdown structure
    ->glossary('API = API (never translate), Laravel = Laravel')
```

The `TranslationPreset` defines a `defaultUserInput()` that renders a language selector populated from the supported locales (`locale.supported`, falling back to `app.supported_locales`; see [Configuration › Locale](configuration.md#locale)). Use `->withDefaultUserInput()` on the action to enable it.

## GenerationPreset

Generates new content based on source data and user instructions.

```php
GenerationPreset::make()
    ->tone('casual')
    ->style('blog post')
    ->audience('developers')
    ->maxLength(500)
```

Defines a `defaultUserInput()` with a "What would you like to generate?" textarea.

## Provider and generation options

Every preset accepts its own provider and generation options, which an action's own setters override:

```php
SummaryPreset::make()
    ->provider('openai', 'gpt-4o-mini')
    ->temperature(0.3)
    ->maxTokens(500)
```

`->maxSteps()`, `->topP()` and `->strictSchema()` are available too. Presets can also get a provider from config (`preset_providers`, see [Configuration › Per-Preset Provider Overrides](configuration.md#per-preset-provider-overrides)).

## Custom Presets

Extend the `Preset` base class to create reusable prompt patterns:

```php
use Statikbe\FilamentSolaris\Prompts\Presets\Preset;
use Statikbe\FilamentSolaris\Support\UserInput;

class SeoPreset extends Preset
{
    protected ?string $keyword = null;

    public function keyword(string $keyword): static
    {
        $this->keyword = $keyword;
        return $this;
    }

    protected function promptView(): string
    {
        // A Blade view in your application
        return 'prompts.seo';
    }

    protected function viewData(): array
    {
        return [
            'keyword' => $this->keyword,
        ];
    }

    // Optional: provide a default user input modal
    public function defaultUserInput(): ?UserInput
    {
        return UserInput::make()
            ->prompt('Target keyword')
            ->placeholder('Enter the primary SEO keyword');
    }
}
```

The Blade view receives all standard prompt variables (`$sourceData`, `$factories`, `$responseSchema`, `$record`, `$locale`, `$localeName`, `$userInput`) plus the preset's `viewData()`.
