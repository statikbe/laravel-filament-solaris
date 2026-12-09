<?php

namespace Statikbe\FilamentSolaris\Generation;

use Closure;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\NotRetryable;
use Statikbe\FilamentSolaris\Contracts\RejectsRow;
use Statikbe\FilamentSolaris\Contracts\RetryDecider;
use Statikbe\FilamentSolaris\Contracts\RowHandler;
use Statikbe\FilamentSolaris\Generation\Concerns\CollectsResults;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;
use Throwable;

/**
 * A results destination that hands generated rows to custom code: per row
 * (`using`) or per AI call (`bulk`). A Closure runs inline only; a class-string
 * is resolved from the container.
 *
 * A failed handler call can be retried in place (spec 55): `tries()` attempts per
 * row (per chunk for `bulk`), waiting `backoff()` seconds in between. An
 * exception that implements {@see NotRetryable} is never retried; for every
 * other one a `retryWhen()` decider decides (default: retry).
 *
 * A handler rejects a row on purpose by throwing a {@see RejectsRow} (e.g.
 * `RowRejected::because('…')`): the row fails with that reason as written, not
 * as an error, never retried and never reported (spec 62). A `bulk` handler
 * rejects its whole chunk that way.
 */
final class Handle
{
    use CollectsResults;

    protected int $tries = 1;

    /** @var int|array<int, int> */
    protected int|array $backoff = [5, 30, 120];

    /** @var class-string<RetryDecider>|(Closure(Throwable): bool)|null */
    protected string|Closure|null $retryWhen = null;

    /**
     * @param  class-string<RowHandler>|class-string<ChunkHandler>|Closure  $handler
     */
    private function __construct(
        protected string|Closure $handler,
        protected bool $perChunk,
    ) {}

    /** @param  class-string<RowHandler>|Closure  $handler */
    public static function using(string|Closure $handler): self
    {
        self::validate($handler, RowHandler::class, 'using');

        return new self($handler, false);
    }

    /** @param  class-string<ChunkHandler>|Closure  $handler */
    public static function bulk(string|Closure $handler): self
    {
        self::validate($handler, ChunkHandler::class, 'bulk');

        return new self($handler, true);
    }

    /** Total attempts per row (per chunk for `bulk`), at least 1; 1 = no retries (the default). */
    public function tries(int $tries): static
    {
        if ($tries < 1) {
            throw new InvalidArgumentException("AiGenerator: Handle::tries() expects at least 1; got {$tries}.");
        }

        $this->tries = $tries;

        return $this;
    }

    /**
     * Seconds to wait before each retry: an int for every retry, or a list per
     * retry (the last value repeats). Each wait is capped at `retries.max_wait`.
     *
     * @param  int|array<int, int>  $seconds
     */
    public function backoff(int|array $seconds): static
    {
        RetryPolicy::assertValidBackoff(
            $seconds,
            'AiGenerator: Handle::backoff() expects non-negative integer seconds.',
            'AiGenerator: Handle::backoff() needs at least one value.',
        );

        $this->backoff = $seconds;

        return $this;
    }

    /**
     * Decide whether an exception that is not {@see NotRetryable} is retried
     * (default: always). NotRetryable still vetoes. A Closure runs inline only;
     * runQueued() needs a class implementing {@see RetryDecider}.
     *
     * @param  class-string<RetryDecider>|(Closure(Throwable): bool)  $decide
     */
    public function retryWhen(string|Closure $decide): static
    {
        if (is_string($decide) && ! is_subclass_of($decide, RetryDecider::class)) {
            throw new InvalidArgumentException('AiGenerator: Handle::retryWhen() expects a Closure or a class implementing '.RetryDecider::class."; got {$decide}.");
        }

        $this->retryWhen = $decide;

        return $this;
    }

    /** @return class-string<RowHandler>|class-string<ChunkHandler>|Closure */
    public function getHandler(): string|Closure
    {
        return $this->handler;
    }

    public function isPerChunk(): bool
    {
        return $this->perChunk;
    }

    public function getTries(): int
    {
        return $this->tries;
    }

    /** @return int|array<int, int> */
    public function getBackoff(): int|array
    {
        return $this->backoff;
    }

    /** @return class-string<RetryDecider>|(Closure(Throwable): bool)|null */
    public function getRetryWhen(): string|Closure|null
    {
        return $this->retryWhen;
    }

    /** @param  class-string  $interface */
    private static function validate(string|Closure $handler, string $interface, string $factory): void
    {
        if (is_string($handler) && ! is_subclass_of($handler, $interface)) {
            throw new InvalidArgumentException("AiGenerator: Handle::{$factory}() expects a Closure or a class implementing {$interface}; got {$handler}.");
        }
    }
}
