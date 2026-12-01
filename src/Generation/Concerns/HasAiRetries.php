<?php

namespace Statikbe\FilamentSolaris\Generation\Concerns;

use InvalidArgumentException;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;

/**
 * AI-call retries for a run (spec 55): a failed AI call whose error is
 * retryable is called again in place, waiting the backoff in between. Off
 * (0 retries) by default.
 */
trait HasAiRetries
{
    protected int $aiRetries = 0;

    /** @var int|array<int, int> */
    protected int|array $aiBackoff = [5, 30, 120];

    /**
     * @param  int  $times  retries after the first attempt (0 = off)
     * @param  int|array<int, int>  $backoff  seconds before each retry: an int for every retry, or a list per retry (the last value repeats)
     */
    public function retries(int $times, int|array $backoff = [5, 30, 120]): static
    {
        if ($times < 0) {
            throw new InvalidArgumentException('AiGenerator: ->retries() needs zero or more retries.');
        }

        RetryPolicy::assertValidBackoff(
            $backoff,
            'AiGenerator: ->retries() backoff values must be zero or more seconds.',
            'AiGenerator: ->retries() backoff needs at least one value.',
        );

        $this->aiRetries = $times;
        $this->aiBackoff = is_array($backoff) ? array_values($backoff) : $backoff;

        return $this;
    }

    public function getRetries(): int
    {
        return $this->aiRetries;
    }

    /**
     * @return int|array<int, int>
     */
    public function getBackoff(): int|array
    {
        return $this->aiBackoff;
    }
}
