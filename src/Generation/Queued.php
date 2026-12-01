<?php

namespace Statikbe\FilamentSolaris\Generation;

use InvalidArgumentException;
use Statikbe\FilamentSolaris\Generation\Concerns\HasAiRetries;
use Statikbe\FilamentSolaris\Generation\Concerns\HasCompletionMessage;

final class Queued
{
    use HasAiRetries;
    use HasCompletionMessage;

    /** @var array<int, class-string> */
    protected array $completionHandlers = [];

    protected bool $attachFailureReport = true;

    protected ?string $queue = null;

    protected ?string $connection = null;

    protected ?int $throttlePerMinute = null;

    protected string $throttleKey = 'solaris';

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<int, class-string>  $handlers
     */
    public function onCompletion(array $handlers): static
    {
        $this->completionHandlers = array_values($handlers);

        return $this;
    }

    public function failureReport(bool $attach = true): static
    {
        $this->attachFailureReport = $attach;

        return $this;
    }

    /**
     * Start options that run the batch, its jobs and the finalizer on this queue.
     */
    public static function on(string $queue): self
    {
        return self::make()->queue($queue);
    }

    /**
     * Run the batch, its jobs and the finalizer on this queue.
     */
    public function queue(string $queue): static
    {
        $this->queue = $queue;

        return $this;
    }

    public function connection(string $connection): static
    {
        $this->connection = $connection;

        return $this;
    }

    /**
     * Cap the run at $perMinute jobs per minute; runs sharing a $key share the cap.
     */
    public function throttle(int $perMinute, string $key = 'solaris'): static
    {
        if ($perMinute < 1) {
            throw new InvalidArgumentException('AiGenerator: Queued::throttle() needs at least 1 job per minute.');
        }

        $this->throttlePerMinute = $perMinute;
        $this->throttleKey = $key;

        return $this;
    }

    public function getQueue(): ?string
    {
        return $this->queue;
    }

    public function getConnection(): ?string
    {
        return $this->connection;
    }

    /**
     * @return array{perMinute: int, key: string}|null
     */
    public function getThrottle(): ?array
    {
        return $this->throttlePerMinute === null
            ? null
            : ['perMinute' => $this->throttlePerMinute, 'key' => $this->throttleKey];
    }

    /**
     * @return array<int, class-string>
     */
    public function getCompletionHandlers(): array
    {
        return $this->completionHandlers;
    }

    public function attachesFailureReport(): bool
    {
        return $this->attachFailureReport;
    }
}
