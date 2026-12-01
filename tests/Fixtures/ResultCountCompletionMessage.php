<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;

/** "<succeeded> done, <results> collected". */
class ResultCountCompletionMessage implements CompletionMessage
{
    public function message(BatchSummary $summary, array $results): ?string
    {
        return "{$summary->succeeded} done, ".count($results).' collected';
    }
}
