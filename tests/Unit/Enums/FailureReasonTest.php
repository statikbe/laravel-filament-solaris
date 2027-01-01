<?php

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;

function httpFailure(int $status): RequestException
{
    return new RequestException(new Response(new PsrResponse($status)));
}

dataset('failures', [
    'rate limit' => [fn () => RateLimitedException::forProvider('anthropic'), FailureReason::RateLimited],
    'overloaded' => [fn () => ProviderOverloadedException::forProvider('anthropic'), FailureReason::Overloaded],
    'credits' => [fn () => InsufficientCreditsException::forProvider('anthropic'), FailureReason::Unavailable],
    'api key' => [fn () => new InvalidApiKeyException('anthropic', new Response(new PsrResponse(401))), FailureReason::Unavailable],
    'a timeout' => [fn () => ProviderConnectionException::forProvider('anthropic', 0, new ConnectionException('cURL error 28: Operation timed out after 50001 ms')), FailureReason::Timeout],
    'no connection' => [fn () => ProviderConnectionException::forProvider('anthropic', 0, new ConnectionException('cURL error 6: Could not resolve host')), FailureReason::Connection],
    'http 403' => [fn () => httpFailure(403), FailureReason::Unavailable],
    'http 408' => [fn () => httpFailure(408), FailureReason::Timeout],
    'http 429' => [fn () => httpFailure(429), FailureReason::RateLimited],
    'http 529' => [fn () => httpFailure(529), FailureReason::Overloaded],
    'http 400' => [fn () => httpFailure(400), FailureReason::Unknown],
    'anything else' => [fn () => new LogicException('boom'), FailureReason::Unknown],
    'an answer that cannot be used' => [fn () => BatchGenerationException::because('cut off', FailureReason::Incomplete), FailureReason::Incomplete],
]);

it('knows why an AI call failed, bare and as Solaris wraps it', function (Closure $make, FailureReason $expected) {
    $e = $make();
    $wrapped = new AiException('x', 0, $e);

    expect(FailureReason::fromThrowable($e))->toBe($expected)
        ->and(FailureReason::fromThrowable($wrapped))->toBe($expected)
        ->and(FailureReason::fromThrowable(new BatchGenerationException('x', 0, $wrapped)))->toBe($expected)
        ->and(FailureReason::causeOf(new BatchGenerationException('x', 0, $wrapped)))->toBe($e::class);
})->with('failures');

it('has a text for every reason in every language', function (string $locale) {
    app()->setLocale($locale);

    $texts = array_map(fn (FailureReason $reason): string => $reason->text('As written.'), FailureReason::cases());

    expect($texts)->each->not->toContain('filament-solaris::')
        ->and(FailureReason::Message->text('As written.'))->toBe('As written.')
        ->and(FailureReason::Message->text(str_repeat('a', 300)))->toHaveLength(203)
        ->and(FailureReason::Unknown->text())->toBe(FailureReason::Other->text())
        ->and(array_unique($texts))->toHaveCount(count(FailureReason::cases()) - 1);

    if ($locale !== 'en') {
        $translated = FailureReason::Unavailable->text();
        app()->setLocale('en');
        expect($translated)->not->toBe(FailureReason::Unavailable->text());
    }
})->with(['en', 'nl', 'fr']);
