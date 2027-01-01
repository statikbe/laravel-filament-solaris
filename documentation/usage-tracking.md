# Usage Tracking

[← Back to README](../README.md)

Every Solaris AI call dispatches one of two events you can listen to for metering, budgeting, or audit purposes:

- **`Statikbe\FilamentSolaris\Events\SolarisResponseReceived`** — fired after each successful call (text, image, or transcription). Carries the laravel/ai `Usage` object (`inputTokens` / `outputTokens`; text calls get a `TextUsage` that adds the cache and reasoning token counts) plus Solaris-specific context: action name, action class, provider/model, call duration, the authenticated user (if any), the Livewire component that owns the form, and laravel/ai's `invocationId`.
- **`Statikbe\FilamentSolaris\Events\SolarisResponseFailed`** — fired when an `AiException` is caught (rate limit, provider outage, configuration error). Same shape, but carries the exception instead of usage, and no `invocationId`.

**Provider and model.** On `SolarisResponseReceived`, `provider` and `model` are the ones the response says were used (laravel/ai's `$response->meta`), so after a failover they name the fallback provider that answered, as a string. They fall back to the requested values (which may be a provider list, a `Lab` enum or `null`) only when the response does not name them. `SolarisResponseFailed` has no response, so it always carries the requested values.

**`invocationId`.** `SolarisResponseReceived::$invocationId` is laravel/ai's id for the agent call (the same id as on laravel/ai's own `AgentPrompted` event), so you can join the two. It is `null` for image and transcription calls.

Solaris does **not** persist anything — apps decide what to do with the data. A typical listener:

```php
use Laravel\Ai\Responses\Data\TextUsage;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;

class TrackAiUsage
{
    public function handle(SolarisResponseReceived $event): void
    {
        $text = $event->usage instanceof TextUsage ? $event->usage : null;

        AiCall::create([
            'action_name'             => $event->actionName,
            'action_class'            => $event->actionClass,
            'user_id'                 => $event->user?->getAuthIdentifier(),
            'invocation_id'           => $event->invocationId,
            // A string on real calls; the requested value (array / Lab / null) only as a fallback.
            'provider'                => is_array($event->provider)
                ? ($event->provider[0] ?? null)
                : (is_object($event->provider) ? $event->provider->value : $event->provider),
            'model'                   => $event->model,
            'input_tokens'            => $event->usage->inputTokens,
            'output_tokens'           => $event->usage->outputTokens,
            // Text calls carry a TextUsage (cache + reasoning detail); image calls an ImageUsage.
            'cache_read_input_tokens' => $text?->cacheReadInputTokens,
            'cache_write_input_tokens'=> $text?->cacheWriteInputTokens,
            'reasoning_tokens'        => $text?->reasoningTokens,
            'duration_ms'             => $event->durationMs,
            'created_at'              => now(),
        ]);
    }
}
```

Register it in `EventServiceProvider` the usual Laravel way. The events also fire under every Solaris fake (`AiFormAction::fake()`, `AiGenerateAction::fake()`, `AiGenerator::fake()`, `ImageGenerationAction::fake()`, the dictation fakes), so you can test your listener without hitting a real provider. The fakes only replace the provider call, so the events come from the real path, with laravel/ai's zero-token usage (`TextUsage`, `ImageUsage` or `TranscriptionUsage`). See [Testing](testing.md).

To act on every AI call, listen to these events. (The protected `SolarisAction::dispatchResponseReceived()` / `dispatchResponseFailed()` hooks are gone.)

**Queued runs and retries.** Queued batch runs dispatch both events from the worker too (`SolarisResponseReceived` per successful call, `SolarisResponseFailed` per failed one). There the action name and class come from the run's config, the user is the one stored on the run row (`null` when there is none), and `livewireComponent` is `null`. With [retries](ai-generator.md#retries) enabled, every failed attempt dispatches `SolarisResponseFailed` and the successful one `SolarisResponseReceived`, so a listener sees each attempt. Under the fakes the worker dispatches them too, so a `Throwable` entry in `fakeEach()` dispatches `SolarisResponseFailed`, inline and on the `sync` queue ([Testing](testing.md#simulating-retries)).

**What the event deliberately does NOT carry:** the prompt text, the source field values, or the AI response. These can be large, may contain PII, and would bloat any listener's storage. Turn on prompt logging (`prompt_logging.enabled`, env `FILAMENT_SOLARIS_PROMPT_LOGGING`; see [Configuration](configuration.md#prompt-logging)) if you need that level of detail for development.

**Versioning note:** these events ship in `0.1.0`. Apps that adopt Solaris on `0.1.x` and don't register a listener can opt into tracking later by registering one — but only future calls will be captured. Plan accordingly.

## Option-match detection event

A third event, **`Statikbe\FilamentSolaris\Events\SolarisOptionMatched`**, fires when an AI value is resolved to a Select/CheckboxList option via an *inexact* strategy (substring or fuzzy). It's the signal for detecting option misclassification in production. See [Component Factories → Option Matching](factories.md#option-matching) for the payload and a sample listener.

## Rate Limiting & Retry

When an AI call fails, the notification tells the user what happened. Exception messages are never shown:

| Exception | Text (`AiFormAction`) | Image (`ImageGenerationAction`) | Transcription (`DictationFieldAction`) |
|---|---|---|---|
| `RateLimitedException` | `notifications.rate_limited` | `notifications.image_generation_rate_limited` | `notifications.transcription_rate_limited` |
| `ProviderOverloadedException` | `notifications.overloaded` | `notifications.overloaded` | `notifications.transcription_overloaded` |
| A timeout | `notifications.timeout` | the same | the same |
| `ProviderConnectionException` | `failure_reasons.connection` | the same | the same |
| `InsufficientCreditsException`, `InvalidApiKeyException` | `failure_reasons.unavailable` | the same | the same |
| any other `AiException` | `notifications.error` | `notifications.image_generation_error` | `notifications.transcription_error` |

The last row is also noted in the [failure log](configuration.md#failure-logging) with the exception's class. Batch runs use the same texts: see [Completion handlers](ai-generate-action.md#completion-handlers).

Translations ship for English, Dutch, and French; override any of these keys in your app's published `lang/vendor/filament-solaris/{locale}/filament-solaris.php` to customise the wording.

**Who retries what.** laravel/ai retries a rate-limited call once itself (when the provider's `Retry-After` is 10 seconds or less) and fails over across the providers you configured. Solaris retries batch runs when you opt in: `->retries()` for AI calls and `Handle::…->tries()` (or `->handlerTries()` on `AiGenerateAction`) for handlers — see [AiGenerator: Retries](ai-generator.md#retries). Single calls and `AiFormAction` are not retried by Solaris, so your own retry logic still applies there.

**Backoff / retry hook.** The `SolarisResponseFailed` event documented above carries the raw exception — listen for it and `instanceof RateLimitedException` to add your own backoff or queued retry where Solaris does not retry (single calls, `AiFormAction`). On an `AiGenerator` / `AiGenerateAction` call, a listener that throws is reported (`report()`) and ignored, so it never fails a paid-for call or replaces the AI error a retry decides on:

```php
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;

class HandleAiRateLimit
{
    public function handle(SolarisResponseFailed $event): void
    {
        if (! $event->exception instanceof RateLimitedException) {
            return;
        }

        // Examples: enqueue a delayed retry, increment a per-user Redis
        // counter, page ops, fall back to a cached previous result …
        RetrySolarisAction::dispatch(
            actionName: $event->actionName,
            user: $event->user,
        )->delay(now()->addSeconds(30));
    }
}
```

On a batch run with `->retries()` enabled, this listener sees every failed attempt; skip those (or rely on the built-in retries) so a call is not retried twice.
