<?php

namespace Statikbe\FilamentSolaris\Livewire\Concerns;

use Livewire\Attributes\On;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/**
 * Host a {@see ReviewStagedRun} component on a Livewire component (spec 59).
 * The review component asks for refine / approve / discard through the
 * {@see ReviewStagedRun::REQUESTED} event; this trait rebuilds the generator on
 * every request through {@see self::stagedReviewGenerator()} — nothing is kept
 * in memory between requests — performs the operation, and answers with
 * {@see ReviewStagedRun::UPDATED} so the component refreshes.
 */
trait HostsStagedReview
{
    /**
     * The generator configured like the one that staged `$run` (prompt, schema,
     * rows, destination, sanitizers…). Built fresh on every request.
     */
    abstract protected function stagedReviewGenerator(SolarisBatchRun $run): AiGenerator;

    /** The `Inline` options the run was staged with (retries, completion handlers and message). */
    protected function stagedReviewOptions(SolarisBatchRun $run): ?Inline
    {
        return null;
    }

    /** Whether this host handles the run — e.g. when several reviews share a page. */
    protected function hostsStagedReview(SolarisBatchRun $run): bool
    {
        return true;
    }

    /** Called after an operation, e.g. to close the overlay after an approve. */
    protected function stagedReviewHandled(string $runId, ReviewOperation $operation, bool $ok): void {}

    #[On(ReviewStagedRun::REQUESTED)]
    public function handleStagedReviewRequest(string $runId, string $operation, ?string $message = null): void
    {
        $op = ReviewOperation::tryFrom($operation);
        $run = SolarisBatchRun::query()->find($runId);

        if ($op === null || $run === null || ! $this->hostsStagedReview($run)) {
            return;
        }

        $ok = $op->handle($this->stagedReviewGenerator($run), $runId, $message, $this->stagedReviewOptions($run));

        $this->dispatch(ReviewStagedRun::UPDATED, runId: $runId, operation: $op->value, ok: $ok);

        $this->stagedReviewHandled($runId, $op, $ok);
    }
}
