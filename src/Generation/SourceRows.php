<?php

namespace Statikbe\FilamentSolaris\Generation;

use InvalidArgumentException;

final class SourceRows extends Rows
{
    protected int $perCall = 10;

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

        return $this;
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
