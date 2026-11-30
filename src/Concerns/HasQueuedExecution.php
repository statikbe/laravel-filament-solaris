<?php

namespace Statikbe\FilamentSolaris\Concerns;

use Closure;
use Filament\Notifications\Notification;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Queued;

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

    /**
     * Run the records loop on the queue (Bus::batch of per-chunk jobs) instead of
     * inline in the request. Opt-in; requires ->forModel() + ->createRecords()/
     * ->updateRecords().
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
