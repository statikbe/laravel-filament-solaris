<?php

namespace Statikbe\FilamentSolaris\Support\Retry;

use Closure;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Statikbe\FilamentSolaris\Contracts\NotRetryable;
use Statikbe\FilamentSolaris\Contracts\RejectsRow;
use Statikbe\FilamentSolaris\Contracts\RetryDecider;
use Throwable;

final class RetryPolicy
{
    /** @var list<int> */
    private array $backoff;

    /**
     * @param  int|array<array-key, int>  $backoff  seconds: int = every retry, list = per retry (last value repeats)
     * @param  Closure(Throwable): bool  $shouldRetry
     * @param  (Closure(Throwable): ?int)|null  $retryAfter
     */
    public function __construct(
        private readonly int $retries,
        int|array $backoff,
        private readonly Closure $shouldRetry,
        private readonly int $maxWaitSeconds,
        private readonly ?Closure $retryAfter = null,
    ) {
        if ($retries < 0) {
            throw new InvalidArgumentException('Retries must be zero or greater.');
        }

        self::assertValidBackoff($backoff, 'Retry backoff values must be non-negative integers.', 'Retry backoff needs at least one value.');

        $this->backoff = array_values((array) $backoff);
    }

    /**
     * Shared by every backoff setter: an empty list or a negative value is rejected.
     *
     * @param  int|array<array-key, int>  $backoff
     */
    public static function assertValidBackoff(int|array $backoff, string $negativeMessage, string $emptyMessage): void
    {
        if ($backoff === []) {
            throw new InvalidArgumentException($emptyMessage);
        }

        foreach ((array) $backoff as $value) {
            if ($value < 0) {
                throw new InvalidArgumentException($negativeMessage);
            }
        }
    }

    public static function none(): self
    {
        return new self(0, 0, fn (): bool => false, 0);
    }

    /**
     * @param  int|list<int>  $backoff
     */
    public static function forAiCalls(int $retries, int|array $backoff, int $maxWait): self
    {
        return new self(
            $retries,
            $backoff,
            self::isRetryableAiFailure(...),
            $maxWait,
            RetryAfter::seconds(...),
        );
    }

    /**
     * @param  int|list<int>  $backoff
     * @param  string|(Closure(Throwable): bool)|null  $retryWhen  Closure or RetryDecider class-string
     */
    public static function forHandlers(int $tries, int|array $backoff, string|Closure|null $retryWhen, int $maxWait): self
    {
        if ($tries < 1) {
            throw new InvalidArgumentException('Tries must be at least 1.');
        }

        return new self(
            $tries - 1,
            $backoff,
            function (Throwable $e) use ($retryWhen): bool {
                // A deliberate rejection (spec 62) is an answer, not a failure: never retried.
                if ($e instanceof NotRetryable || $e instanceof RejectsRow) {
                    return false;
                }

                if ($retryWhen === null) {
                    return true;
                }

                if ($retryWhen instanceof Closure) {
                    return (bool) $retryWhen($e);
                }

                $decider = app($retryWhen);

                return $decider instanceof RetryDecider
                    ? $decider->shouldRetry($e)
                    : throw new InvalidArgumentException("[{$retryWhen}] must implement ".RetryDecider::class.'.');
            },
            $maxWait,
        );
    }

    /**
     * @param  Closure(int): mixed  $step  receives the zero-based attempt number
     */
    public function run(Closure $step): mixed
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $step($attempt);
            } catch (Throwable $e) {
                if ($attempt >= $this->retries || ! ($this->shouldRetry)($e)) {
                    throw $e;
                }

                Sleep::for($this->waitFor($attempt, $e))->seconds();
            }
        }
    }

    public function waitFor(int $retryIndex, Throwable $e): int
    {
        $backoff = $this->backoff[min($retryIndex, count($this->backoff) - 1)];
        $retryAfter = $this->retryAfter === null ? 0 : (($this->retryAfter)($e) ?? 0);

        return min(max($backoff, $retryAfter), $this->maxWaitSeconds);
    }

    private static function isRetryableAiFailure(Throwable $e): bool
    {
        $failoverable = false;

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof InsufficientCreditsException) {
                return false;
            }

            $failoverable = $failoverable || $current instanceof FailoverableException;
        }

        return $failoverable;
    }
}
