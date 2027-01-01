# Prompt Builders

[← Back to README](../README.md)

The `PromptBuilder` interface (`Statikbe\FilamentSolaris\Contracts\PromptBuilder`) has two methods, `build()` and `defaultUserInput(): ?UserInput`:

```php
public function build(
    string|View $instruction,
    array $sourceData,
    array $factories,
    ?Model $record = null,
    ?string $locale = null,
    array $userInput = [],
): string;
```

## Inline Prompts

Used when you call `->prompt('...')` with a string. Renders the `base-wrapper.blade.php` template which includes:
- A system preamble
- Your instruction
- User input section (if present)
- Locale hint (for non-English locales)
- Source data formatted as key-value pairs
- JSON response schema block

## View Prompts

Used when you call `->prompt(view('...'))`. The provided Blade view is rendered with all standard variables. You control the full prompt structure.

## Custom Prompt Builders

Implement `PromptBuilder` directly for full control:

```php
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Statikbe\FilamentSolaris\Contracts\PromptBuilder;
use Statikbe\FilamentSolaris\Support\PromptCallSettings;
use Statikbe\FilamentSolaris\Support\UserInput;

class MyPromptBuilder implements PromptBuilder
{
    public function build(
        string|View $instruction,
        array $sourceData,
        array $factories,
        ?Model $record = null,
        ?string $locale = null,
        array $userInput = [],
    ): string {
        // Build the prompt however you want
        return "...";
    }

    public function defaultUserInput(): ?UserInput
    {
        return null;
    }

    // What this prompt wants for its AI call: provider, model, timeout, options
    public function callSettings(): PromptCallSettings
    {
        return new PromptCallSettings;
    }
}
```

Or extend `AbstractPromptBuilder`, and you only need `build()`.

Use it on an action:

```php
AiFormAction::make('custom')
    ->sourceFields(['title'])
    ->targetField('body')
    ->promptBuilder(new MyPromptBuilder())
```
