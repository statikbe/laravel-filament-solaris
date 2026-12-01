<?php

namespace Statikbe\FilamentSolaris\Support\Batch\Sinks;

use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchSink;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\DiscardedOutput;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\HookError;

final class InMemoryBatchSink implements BatchSink
{
    protected int $succeeded = 0;

    /** @var array<int, FailedRecord> */
    protected array $failures = [];

    /** @var array<int, DiscardedOutput> */
    protected array $discarded = [];

    /** @var array<int, HookError> */
    protected array $hookErrors = [];

    /** @var array<int, CollectedResult> */
    protected array $results = [];

    public function record(BatchOutcome $outcome): void
    {
        $this->hookErrors = array_merge($this->hookErrors, $outcome->hookErrors);
        $this->succeeded += $outcome->succeeded;
        $this->failures = array_merge($this->failures, $outcome->failures);
        $this->discarded = array_merge($this->discarded, $outcome->discarded);
        $this->results = array_merge($this->results, $outcome->results);
    }

    public function succeeded(): int
    {
        return $this->succeeded;
    }

    /** @return array<int, FailedRecord> */
    public function failures(): array
    {
        return $this->failures;
    }

    /** @return array<int, HookError> */
    public function hookErrors(): array
    {
        return $this->hookErrors;
    }

    /** @return array<int, DiscardedOutput> */
    public function discarded(): array
    {
        return $this->discarded;
    }

    /** @return array<int, CollectedResult> */
    public function results(): array
    {
        return $this->results;
    }
}
