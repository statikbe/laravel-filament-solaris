<?php

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Contracts\NotRetryable;
use Statikbe\FilamentSolaris\Contracts\RetryDecider;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;

class PolicyNotRetryable extends RuntimeException implements NotRetryable {}

class PolicyDecider implements RetryDecider
{
    public function shouldRetry(Throwable $e): bool
    {
        return $e->getMessage() === 'again';
    }
}

function failingStep(int $failures, Throwable $e): Closure
{
    $calls = 0;

    return function () use (&$calls, $failures, $e) {
        if ($calls++ < $failures) {
            throw $e;
        }

        return 'ok';
    };
}

function rateLimited(array $headers = []): RateLimitedException
{
    $request = new RequestException(new Response(new PsrResponse(429, $headers)));

    return RateLimitedException::forProvider('openai', 429, $request);
}

beforeEach(fn () => Sleep::fake());

it('runs once and rethrows with none()', function () {
    $calls = 0;

    try {
        RetryPolicy::none()->run(function () use (&$calls) {
            $calls++;
            throw new RuntimeException('x');
        });
        $this->fail('expected throw');
    } catch (RuntimeException) {
    }

    expect($calls)->toBe(1);
    Sleep::assertNeverSlept();
});

it('retries until success and passes the attempt number', function () {
    $policy = new RetryPolicy(3, 2, fn () => true, 60);
    $seen = [];

    $result = $policy->run(function (int $attempt) use (&$seen) {
        $seen[] = $attempt;
        if ($attempt < 2) {
            throw new RuntimeException('x');
        }

        return 'done';
    });

    expect($result)->toBe('done')->and($seen)->toBe([0, 1, 2]);
    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(2)->seconds()]);
});

it('rethrows the last exception when attempts are exhausted', function () {
    $policy = new RetryPolicy(2, 1, fn () => true, 60);
    $n = 0;

    try {
        $policy->run(function () use (&$n) {
            throw new RuntimeException('fail '.++$n);
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('fail 3');
    }
});

it('uses a backoff list with the last value repeating', function () {
    $policy = new RetryPolicy(4, [1, 5], fn () => true, 60);
    $policy->run(failingStep(4, new RuntimeException('x')));

    Sleep::assertSequence([
        Sleep::for(1)->seconds(), Sleep::for(5)->seconds(), Sleep::for(5)->seconds(), Sleep::for(5)->seconds(),
    ]);
});

it('caps waits at max wait', function () {
    $policy = new RetryPolicy(1, 500, fn () => true, 60);
    $policy->run(failingStep(1, new RuntimeException('x')));

    Sleep::assertSequence([Sleep::for(60)->seconds()]);
});

it('does not retry when shouldRetry says no', function () {
    $policy = new RetryPolicy(3, 1, fn () => false, 60);

    expect(fn () => $policy->run(failingStep(1, new RuntimeException('x'))))->toThrow(RuntimeException::class);
    Sleep::assertNeverSlept();
});

it('validates arguments', function () {
    expect(fn () => new RetryPolicy(-1, 1, fn () => true, 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RetryPolicy(1, -1, fn () => true, 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RetryPolicy(1, [1, -2], fn () => true, 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RetryPolicy(1, [], fn () => true, 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RetryPolicy::forHandlers(0, 1, null, 60))->toThrow(InvalidArgumentException::class);
});

it('retries failoverable AI exceptions', function (Throwable $e) {
    RetryPolicy::forAiCalls(1, 1, 60)->run(failingStep(1, $e));

    Sleep::assertSequence([Sleep::for(1)->seconds()]);
})->with([
    'rate limited' => fn () => rateLimited(),
    'overloaded' => fn () => ProviderOverloadedException::forProvider('openai', 529),
    'connection' => fn () => ProviderConnectionException::forProvider('openai', 0),
]);

it('does not retry non-retryable AI failures', function (Throwable $e) {
    expect(fn () => RetryPolicy::forAiCalls(2, 1, 60)->run(failingStep(1, $e)))->toThrow($e::class);
    Sleep::assertNeverSlept();
})->with([
    'insufficient credits' => fn () => InsufficientCreditsException::forProvider('openai', 402),
    'runtime' => fn () => new RuntimeException('x'),
]);

it('does not retry an invalid api key', function () {
    $e = new InvalidApiKeyException('openai', new Response(new PsrResponse(401)));

    expect(fn () => RetryPolicy::forAiCalls(2, 1, 60)->run(failingStep(1, $e)))->toThrow(InvalidApiKeyException::class);
    Sleep::assertNeverSlept();
});

it('detects a failoverable exception wrapped in a BatchGenerationException', function () {
    $wrapped = new BatchGenerationException('wrapped', 0, rateLimited());

    expect(RetryPolicy::forAiCalls(1, 1, 60)->run(failingStep(1, $wrapped)))->toBe('ok');
});

it('honours Retry-After above the backoff', function () {
    RetryPolicy::forAiCalls(1, 5, 60)->run(failingStep(1, rateLimited(['Retry-After' => '45'])));

    Sleep::assertSequence([Sleep::for(45)->seconds()]);
});

it('caps Retry-After at max wait', function () {
    RetryPolicy::forAiCalls(1, 5, 60)->run(failingStep(1, rateLimited(['Retry-After' => '600'])));

    Sleep::assertSequence([Sleep::for(60)->seconds()]);
});

it('honours an HTTP-date Retry-After', function () {
    $this->freezeTime();
    $date = now()->addSeconds(20)->utc()->format('D, d M Y H:i:s').' GMT';

    RetryPolicy::forAiCalls(1, 5, 60)->run(failingStep(1, rateLimited(['Retry-After' => $date])));

    Sleep::assertSequence([Sleep::for(20)->seconds()]);
});

it('retries handlers by default but not NotRetryable', function () {
    expect(RetryPolicy::forHandlers(2, 1, null, 60)->run(failingStep(1, new RuntimeException('x'))))->toBe('ok');

    expect(fn () => RetryPolicy::forHandlers(3, 1, null, 60)->run(failingStep(1, new PolicyNotRetryable('x'))))
        ->toThrow(PolicyNotRetryable::class);
});

it('never retries a row rejection, whatever retryWhen says', function () {
    $calls = 0;
    $step = function () use (&$calls): never {
        $calls++;

        throw RowRejected::because('taken');
    };

    expect(fn () => RetryPolicy::forHandlers(3, 1, fn (): bool => true, 60)->run($step))
        ->toThrow(RowRejected::class, 'taken')
        ->and($calls)->toBe(1);
});

it('lets a closure retryWhen decide', function () {
    $policy = RetryPolicy::forHandlers(3, 1, fn (Throwable $e) => $e->getMessage() === 'again', 60);

    expect($policy->run(failingStep(1, new RuntimeException('again'))))->toBe('ok');
    expect(fn () => $policy->run(failingStep(1, new RuntimeException('stop'))))->toThrow(RuntimeException::class);
});

it('resolves a RetryDecider class', function () {
    $policy = RetryPolicy::forHandlers(3, 1, PolicyDecider::class, 60);

    expect($policy->run(failingStep(1, new RuntimeException('again'))))->toBe('ok');
    expect(fn () => $policy->run(failingStep(1, new RuntimeException('stop'))))->toThrow(RuntimeException::class);
});
