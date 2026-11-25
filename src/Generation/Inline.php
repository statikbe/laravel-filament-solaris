<?php

namespace Statikbe\FilamentSolaris\Generation;

final class Inline
{
    protected bool $tracked = false;

    /** @var array<int, class-string> */
    protected array $completionHandlers = [];

    protected bool $attachFailureReport = true;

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

    public function track(bool $on = true): static
    {
        $this->tracked = $on;

        return $this;
    }

    public function isTracked(): bool
    {
        return $this->tracked;
    }
}
