<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;

class ThrowingCompletionMessage implements CompletionMessage
{
    public function message(BatchSummary $summary, array $results): ?string
    {
        throw new RuntimeException('message boom');
    }
}
