<?php

namespace Statikbe\FilamentSolaris\Generation\Concerns;

/**
 * Opt-in result collection on a results destination (spec 56): one result per
 * accepted row, linked to the written / returned model or holding the
 * handler's JSON-encoded return value. Off by default.
 */
trait CollectsResults
{
    protected bool $collectResults = false;

    public function collectResults(bool $collect = true): static
    {
        $this->collectResults = $collect;

        return $this;
    }

    public function collectsResults(): bool
    {
        return $this->collectResults;
    }
}
