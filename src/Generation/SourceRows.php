<?php

namespace Statikbe\FilamentSolaris\Generation;

use InvalidArgumentException;

final class SourceRows extends Rows
{
    protected int $perCall = 10;

    protected bool $perCallExplicit = false;

    /** @var array<int, string> */
    protected array $context = [];

    /**
     * @param  iterable<mixed>  $source
     */
    public function __construct(protected iterable $source) {}

    public function perCall(int $n = 10): static
    {
        if ($n < 1) {
            throw new InvalidArgumentException('AiGenerator: Rows::from()->perCall() needs at least 1.');
        }

        $this->perCall = $n;
        $this->perCallExplicit = true;

        return $this;
    }

    /**
     * One AI call per row instead of batching rows into a call.
     */
    public function onePerCall(): PerRowSource
    {
        if ($this->perCallExplicit) {
            throw new InvalidArgumentException('AiGenerator: ->onePerCall() and ->perCall() are mutually exclusive.');
        }

        return new PerRowSource($this->source, $this->context, $this->userInput);
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function context(array $columns): static
    {
        $this->context = $columns;

        return $this;
    }

    /**
     * @return iterable<mixed>
     */
    public function getSource(): iterable
    {
        return $this->source;
    }

    public function getPerCall(): int
    {
        return $this->perCall;
    }

    /**
     * @return array<int, string>
     */
    public function getContext(): array
    {
        return $this->context;
    }
}
