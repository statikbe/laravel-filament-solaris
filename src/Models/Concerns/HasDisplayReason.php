<?php

namespace Statikbe\FilamentSolaris\Models\Concerns;

/**
 * The reason a review screen shows (spec 60) for a model with `reason` and
 * `is_error`: a reason built from a caught exception's message (`is_error`,
 * set where it is recorded) may carry internals — SQL, paths, hosts — and
 * other users may see it, so it is replaced by a generic text unless
 * `app.debug` is on. Other reasons (the AI's own, package-worded ones) are
 * shown as recorded. The failure report and the logs keep the detail.
 */
trait HasDisplayReason
{
    public function displayReason(): ?string
    {
        if ($this->reason === null || ! $this->is_error || config('app.debug')) {
            return $this->reason;
        }

        return (string) filament_solaris_trans('reviews.page.problem_error');
    }
}
