<?php

namespace Statikbe\FilamentSolaris\Livewire\Concerns;

use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/**
 * Host a {@see ReviewStagedRun} component on a Livewire component (spec 59).
 * The review component asks for refine / approve / discard through the
 * {@see ReviewStagedRun::REQUESTED} event; this trait checks the request is for
 * the run this host opened ({@see self::openStagedReview()}), authorises the
 * signed-in user as its owner, rebuilds the generator through
 * {@see self::stagedReviewGenerator()} — nothing is kept in memory between
 * requests — performs the operation, and answers with
 * {@see ReviewStagedRun::UPDATED} so the component refreshes.
 */
trait HostsStagedReview
{
    /** The run this host opened for review — the only run it acts on by default. */
    #[Locked]
    public ?string $stagedReviewRunId = null;

    /**
     * The generator configured like the one that staged `$run` (prompt, schema,
     * rows, destination, sanitizers…). Built fresh on every request, and only
     * after the signed-in user was authorised as the run's owner.
     */
    abstract protected function stagedReviewGenerator(SolarisBatchRun $run): AiGenerator;

    /** Bind this host to the run it shows for review. Call it when opening the review. */
    protected function openStagedReview(string $runId): void
    {
        $this->stagedReviewRunId = $runId;
    }

    /** The `Inline` options the run was staged with (retries, completion handlers and message). */
    protected function stagedReviewOptions(SolarisBatchRun $run): ?Inline
    {
        return null;
    }

    /** The action name the host's runs are staged under; when set, a run with another name is not handled. */
    protected function stagedReviewActionName(): ?string
    {
        return null;
    }

    /**
     * Whether this host handles the run: by default only the run it opened
     * (and, when {@see self::stagedReviewActionName()} is set, only a run of that
     * action). A host reviewing several runs overrides this with its own check.
     * Runs it does not handle are ignored silently — another host may own them.
     */
    protected function hostsStagedReview(SolarisBatchRun $run): bool
    {
        $actionName = $this->stagedReviewActionName();

        return $this->stagedReviewRunId !== null
            && $run->getKey() === $this->stagedReviewRunId
            && ($actionName === null || $run->action_name === $actionName);
    }

    /** Called after an operation, e.g. to close the overlay after an approve. */
    protected function stagedReviewHandled(string $runId, ReviewOperation $operation, bool $ok): void {}

    #[On(ReviewStagedRun::REQUESTED)]
    /**
     * @param  array<int, mixed>|null  $rows  the row ids of a {@see ReviewOperation::RefineAll} (spec 64), checked against the run by the generator
     */
    public function handleStagedReviewRequest(string $runId, string $operation, ?string $message = null, ?array $rows = null): void
    {
        $op = ReviewOperation::tryFrom($operation);
        $run = SolarisBatchRun::query()->find($runId);

        if ($op === null || $run === null || ! $this->hostsStagedReview($run)) {
            return;
        }

        $ok = $op->handle(
            $runId,
            fn (SolarisBatchRun $run): AiGenerator => $this->stagedReviewGenerator($run),
            $message,
            fn (SolarisBatchRun $run): ?Inline => $this->stagedReviewOptions($run),
            $rows,
        );

        $this->dispatch(ReviewStagedRun::UPDATED, runId: $runId, operation: $op->value, ok: $ok);

        $this->stagedReviewHandled($runId, $op, $ok);
    }
}
