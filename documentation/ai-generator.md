# AiGenerator

[← Back to README](../README.md)

`AiGenerator` is the headless engine behind `AiGenerateAction`. Use it wherever there is no
Filament action — a job, a listener, a command, a controller.

```php
use Statikbe\FilamentSolaris\Generation\AiGenerator;

$result = AiGenerator::make()
    ->prompt('Suggest a title for this article: '.$article->body)
    ->schema(fn ($s) => ['title' => $s->string()])
    ->runInline();

$result->data['title'];
```

A failed call throws `Laravel\Ai\Exceptions\AiException`.

When [prompt logging](configuration.md) is enabled (`prompt_logging.enabled`), single calls log
the prompt, the agent's schema and the response, like the Filament actions do.

## Conversational calls

`conversational()` makes the call conversational: the model also returns a `_message` (a short
note to the user) beside the structured data, and the conversation is attached to the user
when one is known (`forUser()`).

```php
$result = AiGenerator::make()
    ->prompt('Draft a reply to this ticket: '.$ticket->body)
    ->schema(fn ($s) => ['reply' => $s->string()])
    ->conversational()
    ->forUser($user)
    ->runInline();
```

Conversational mode only applies to a single call. Combining it with a batch run (source
records, `batchSize()`) throws an `InvalidArgumentException`.

## Schemas from a model and sanitizers

A single call can derive its schema from an Eloquent model with `forModel()`, narrowed by
`only()`, `except()`, `columnHints()` and `columnEnums()` — the same schema a batch run uses.

```php
$result = AiGenerator::make()
    ->prompt('Draft a category for: '.$brief)
    ->forModel(Category::class)
    ->except(['slug'])
    ->columnHints(['description' => 'One short sentence.'])
    ->sanitize(new StripTagsSanitizer)
    ->runInline();
```

`forModel()` and `->schema()` both define the response schema; setting both on a single call
throws an `InvalidArgumentException`. Use one.

`sanitize()` and `sanitizeField()` clean the generated string values. `$result->data` holds the
sanitized values; `$result->response` is the raw laravel/ai response, untouched. Only top-level
string values are sanitized: strings nested inside arrays are left as they are. On a
`conversational()` call the model's `_message` is a top-level string too, so it is sanitized as
well — it is shown to the user in the preview conversation.

## Batch-only setters

`sourceRecords()`, `count()`, `batchSize()`, `promptContextColumns()`, `userInput()`,
`trackBatchRuns()`, `onCompletion()` and `withFailureReport()` only apply to a batch run.
On a single call (no `createRecords()` / `updateRecords()`) they throw an
`InvalidArgumentException` naming the offending setters, instead of being silently ignored.
This also applies when a setter is called with its default value, such as `->count(1)`.
Switching a batch feature off (`->trackBatchRuns(false)`, `->withFailureReport(false)`) is
harmless on a single call and does not throw.

> Full reference for the batch and queued surface (`forModel()`, `sourceRecords()`,
> `createRecords()`, `runQueued()`, …) is still to come. Until then, the fluent methods
> mirror [AiGenerateAction](ai-generate-action.md).

## Reusable generators

When the same generator runs from several places — an upload action, an intake listener,
a re-run button — define it once as a subclass and configure it in `setUp()`:

```php
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;

class InvoiceExtractor extends AiGenerator
{
    protected function setUp(): void
    {
        $this->prompt(view('prompts.invoice'))
            ->forModel(Invoice::class)
            ->createRecords()
            ->sanitize(new StripTagsSanitizer);
    }
}
```

Each call site then takes a fresh instance and adds what is specific to that run — here, the
invoice file the model extracts a new `Invoice` record from:

```php
InvoiceExtractor::make()->attachments([$file])->runInline();

// A call site can still override a default:
InvoiceExtractor::make()->provider('anthropic')->attachments([$file])->runInline();
```

`setUp()` runs however the instance is built — `new`, `make()`, or the container (so
type-hinting `InvoiceExtractor` in a job's `handle()` works too). Configure in `setUp()`, not
in the constructor; if you do override `__construct()`, call `parent::__construct()`.

### One instance per run

A generator is a mutable builder: every setter changes the instance. That is harmless as
long as each run gets its own instance.

- **Do:** `InvoiceExtractor::make()` per run, or `app()->bind(InvoiceExtractor::class, …)`.
- **Don't:** `app()->singleton(InvoiceExtractor::class, …)`, or a configured instance on a
  static or shared property.

Why: under `queue:work` or Octane the PHP process lives across many jobs or requests, and
so does a singleton. Per-run state — `attachments()`, `sourceRecords()`, `userInput()` —
set by one run stays on the instance. If the next run takes a path that does not set it,
the previous run's data (say, another customer's invoice) goes with the call.

Reusing an instance you do not change between runs is fine.
