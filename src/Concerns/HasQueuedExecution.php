<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Filament\Notifications\Notification;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Support\Retry\RetryPolicy;

/**
 * Queued-execution opt-in for AiGenerateAction: the `->queued()` flag, its
 * Filament-DI evaluation, and the "started" notification. The dispatch machinery
 * itself (run config snapshot, chunk descriptors, prompt rendering, Bus::batch)
 * lives in {@see AiGenerator::runQueued()} —
 * the action just builds the generator and chooses the queued terminal.
 */
trait HasQueuedExecution
{
    protected bool|Closure $queued = false;

    protected string|Closure|null $queueName = null;

    protected string|Closure|null $queueConnectionName = null;

    protected int|Closure|null $throttlePerMinute = null;

    protected string $throttleKey = 'solaris';

    protected int|Closure|null $aiRetries = null;

    /** @var int|array<int, int> */
    protected int|array $aiBackoff = [5, 30, 120];

    protected ?int $handlerTries = null;

    /** @var int|array<int, int>|null */
    protected int|array|null $handlerBackoff = null;

    /**
     * Run on the queue (Bus::batch of per-chunk jobs, or one job without
     * ->sourceRecords()) instead of inline in the request. Opt-in; a handler must
     * be a class. A custom ->outputSchema() single call cannot be queued.
     */
    public function queued(bool|Closure $queued = true): static
    {
        $this->queued = $queued;

        return $this;
    }

    /**
     * The queue a queued run's batch, jobs and finalizer go on. Overrides the
     * plugin/config default; ignored on inline runs.
     */
    public function queue(string|Closure $queue): static
    {
        $this->queueName = $queue;

        return $this;
    }

    /**
     * The queue connection of a queued run. Overrides the plugin/config default;
     * ignored on inline runs.
     */
    public function queueConnection(string|Closure $connection): static
    {
        $this->queueConnectionName = $connection;

        return $this;
    }

    /**
     * Cap a queued run at $perMinute jobs per minute; runs sharing a $key share the
     * cap. Ignored on inline runs.
     */
    public function throttle(int|Closure $perMinute, string $key = 'solaris'): static
    {
        $this->throttlePerMinute = $perMinute;
        $this->throttleKey = $key;

        return $this;
    }

    /**
     * Retry a failed AI call in place, up to $times more times, waiting $backoff
     * seconds before each retry (an int for all, or a list per retry). A Closure
     * is evaluated with `$userInput`. Applies to inline and queued runs.
     *
     * @param  int|array<int, int>  $backoff
     */
    public function retries(int|Closure $times, int|array $backoff = [5, 30, 120]): static
    {
        if (is_int($times) && $times < 0) {
            throw new InvalidArgumentException("AiGenerateAction: ->retries() needs zero or more retries; got {$times}.");
        }

        RetryPolicy::assertValidBackoff(
            $backoff,
            'AiGenerateAction: ->retries() backoff values must be zero or more seconds.',
            'AiGenerateAction: ->retries() backoff needs at least one value.',
        );

        $this->aiRetries = $times;
        $this->aiBackoff = $backoff;

        return $this;
    }

    /**
     * Total attempts per row (per chunk for a chunk handler). Only used with
     * ->handleUsing() / ->handleChunkUsing(); ignored otherwise.
     */
    public function handlerTries(int $tries): static
    {
        if ($tries < 1) {
            throw new InvalidArgumentException("AiGenerateAction: ->handlerTries() expects at least 1; got {$tries}.");
        }

        $this->handlerTries = $tries;

        return $this;
    }

    /**
     * Seconds to wait before each handler retry. Only used with a handler;
     * ignored otherwise.
     *
     * @param  int|array<int, int>  $seconds
     */
    public function handlerBackoff(int|array $seconds): static
    {
        RetryPolicy::assertValidBackoff(
            $seconds,
            'AiGenerateAction: ->handlerBackoff() expects non-negative integer seconds.',
            'AiGenerateAction: ->handlerBackoff() needs at least one value.',
        );

        $this->handlerBackoff = $seconds;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function applyRetries(Inline|Queued $options, array $userInput): void
    {
        $times = $this->evaluate($this->aiRetries, ['userInput' => $userInput]);

        if ($times !== null) {
            $options->retries((int) $times, $this->aiBackoff);
        }
    }

    protected function applyHandlerRetries(Handle $handle): Handle
    {
        if ($this->handlerTries !== null) {
            $handle->tries($this->handlerTries);
        }

        if ($this->handlerBackoff !== null) {
            $handle->backoff($this->handlerBackoff);
        }

        return $handle;
    }

    /**
     * Applies only what the action set, so plugin/config defaults still win
     * otherwise. A closure returning null counts as not set.
     *
     * @param  array<string, mixed>  $userInput
     */
    protected function applyQueueOptions(Queued $queued, array $userInput): Queued
    {
        $queue = $this->evaluate($this->queueName, ['userInput' => $userInput]);
        $connection = $this->evaluate($this->queueConnectionName, ['userInput' => $userInput]);
        $perMinute = $this->evaluate($this->throttlePerMinute, ['userInput' => $userInput]);

        if ($queue !== null) {
            $queued->queue((string) $queue);
        }

        if ($connection !== null) {
            $queued->connection((string) $connection);
        }

        if ($perMinute !== null) {
            $queued->throttle((int) $perMinute, $this->throttleKey);
        }

        return $queued;
    }

    /**
     * @param  array<string, mixed>  $userInput
     */
    protected function isQueued(array $userInput = []): bool
    {
        return (bool) ($this->queued instanceof Closure
            ? $this->evaluate($this->queued, ['userInput' => $userInput])
            : $this->queued);
    }

    protected function sendQueuedStartedNotification(): void
    {
        Notification::make()
            ->title(filament_solaris_trans('notifications.batch_queued'))
            ->success()
            ->send();
    }
}
