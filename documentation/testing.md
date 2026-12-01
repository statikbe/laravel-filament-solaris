# Testing

The package provides a fake system that intercepts AI calls and returns predetermined responses. No API calls are made during tests.

## Basic Usage

```php
use Statikbe\FilamentSolaris\Actions\AiFormAction;

it('fills the summary field', function () {
    AiFormAction::fake(['summary' => 'A concise summary of the article.']);

    // ... trigger the action via Livewire testing ...

    AiFormAction::assertCalled();
});
```

### Per-field metadata

When an action uses `->fieldMetadata()`, the model answers every target field with an
envelope, so the fake response must have the same shape. A plain value counts as a failed
field.

```php
AiFormAction::fake([
    'summary'  => ['value' => 'A concise summary.', 'evidence' => 'derived'],
    'category' => ['value' => 'tech', 'evidence' => 'verbatim'],
]);
```

The presets use the same envelope: `EvidenceMetadata` expects an `evidence` key (a case value
such as `verbatim`), and `ConfidenceMetadata` a numeric `confidence` between 0 and 1 (plus
`reasoning` when enabled):

```php
AiFormAction::fake([
    'summary' => ['value' => 'A concise summary.', 'confidence' => 0.9],
]);
```

## Simulating Errors

```php
// API error
AiFormAction::fakeError('Service unavailable');

// Timeout
AiFormAction::fakeTimeout();

// Partial failure (null values are treated as failed fields)
AiFormAction::fakePartial([
    'summary' => 'This worked',
    'category_id' => null,  // this field will fail
]);
```

## Simulating retries

`AiGenerateActionFake::fakeEach()` accepts a `Throwable` as an entry: it is thrown for that call instead of returning a response. Entries are consumed in order and a retry consumes the next one, so you can test a retry setup without a provider:

```php
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\RateLimitedException;

Sleep::fake();

AiGenerateAction::fakeEach([
    new RateLimitedException('Slow down'),            // first call: rate limited
    ['records' => [...], 'failed' => []],             // the retry: succeeds
]);

// ... run an action with ->retries(2)

Sleep::assertSleptTimes(1);
```

Waits use Laravel's `Sleep`, so call `Sleep::fake()` and assert the seconds waited. Retries wrap the fake too, and a non-retryable `Throwable` (such as `InvalidApiKeyException`) fails at once.

Two behaviours differ between the inline path and the queue worker. The inline fake dispatches `SolarisResponseFailed` for a `Throwable` entry, like a real failed call. The worker's fake branch (a queued run in a test) dispatches no usage events at all.

On a real (non-fake) queued run, the worker looks up the run's user only when a listener for `SolarisResponseReceived` or `SolarisResponseFailed` is registered, to save two queries per job. `Event::fake()` hides listeners, so under `Event::fake()` with no listener registered a worker-dispatched event carries `$event->user === null`. Register a listener before faking (for example `Event::listen(SolarisResponseReceived::class, fn () => null);`), or don't assert on the user.

If you fake laravel/ai's own agent (`Agent::fake()`) instead, note that it does not advance past an entry closure that throws: it repeats that entry forever. Use a sequence closure that counts calls and throws only on the ones you want.

## Assertions

```php
// Assert the action was called
AiFormAction::assertCalled();

// Assert it was called N times
AiFormAction::assertCalledTimes(2);

// Assert it was never called
AiFormAction::assertNotCalled();

// Inspect source data and prompt
AiFormAction::assertCalledWith(function (array $sourceData, string $prompt) {
    expect($sourceData['title'])->toBe('My Article');
    expect($prompt)->toContain('summary');
});

// Inspect provider, model, and timeout
AiFormAction::assertCalledWith(function (array $sourceData, string $prompt, $provider, $model, $timeout) {
    expect($provider)->toBe('openai');
    expect($model)->toBe('gpt-4o');
    expect($timeout)->toBe(120);
});
```

## Per-Action Fakes

```php
AiFormAction::fake(['summary' => 'Default summary'])
    ->forAction('classify')  // override for a specific action name
    ->forAction('translate');
```

## Testing DictationFieldAction

```php
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;

// Fake pure transcription
DictationFieldAction::fake('This is the transcribed text.');

// Fake transcription + AI processing
DictationFieldAction::fake('Meeting notes about deadlines.', aiResponse: [
    'summary' => 'Discussion about project deadlines.',
    'category_id' => 'meetings',
]);

// Assertions
DictationFieldAction::assertCalled();
DictationFieldAction::assertTranscribed();
DictationFieldAction::assertTranscribedWith(function (string $transcript) {
    expect($transcript)->toContain('meeting');
});
```

## Testing ImageGenerationAction

```php
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;

// Fake image generation with a predetermined stored path
ImageGenerationAction::fake('ai-images/fake-image.png');

// ... trigger the action via Livewire testing ...

// Assertions
ImageGenerationAction::assertCalled();
ImageGenerationAction::assertCalledTimes(1);
ImageGenerationAction::assertNotCalled();

// Inspect prompt, size, quality, provider, model
ImageGenerationAction::assertCalledWith(function (string $prompt, ?string $size, ?string $quality, $provider, ?string $model) {
    expect($prompt)->toContain('product photo');
    expect($size)->toBe('3:2');
    expect($quality)->toBe('high');
    expect($provider)->toBe('openai');
});
```

## Auto-Reset Trait

Use `WithAiFormActionFake` to automatically reset all fakes after each test:

```php
use Statikbe\FilamentSolaris\Testing\WithAiFormActionFake;

class MyTest extends TestCase
{
    use WithAiFormActionFake;

    // AiFormActionFake, DictationFieldActionFake, and ImageGenerationActionFake
    // are all reset automatically after each test
}
```
