<?php

namespace Statikbe\FilamentSolaris\Exceptions;

use RuntimeException;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;

/**
 * A review action on a staged run (spec 59) that cannot go ahead. The message
 * is translated, so the review UI can show it to the user as is.
 */
class StagedRunException extends RuntimeException
{
    public static function notStaged(SolarisBatchRun $run): self
    {
        return new self((string) filament_solaris_trans('review.not_staged', ['status' => $run->status->value]));
    }

    /** The acting user is not the user the run was staged for. */
    public static function notOwner(): self
    {
        return new self((string) filament_solaris_trans('review.not_owner'));
    }

    /** The review UI needs an owner: a run staged without a user is only reviewable headless. */
    public static function notReviewable(): self
    {
        return new self((string) filament_solaris_trans('review.not_reviewable'));
    }

    /**
     * The run was staged in another Filament tenant (or in one, reviewed
     * outside it). Worded like a missing review, so it reveals nothing.
     */
    public static function otherTenant(): self
    {
        return new self((string) filament_solaris_trans('review.notifications.not_found'));
    }

    /** The run needs its encrypted config, and that is gone or cannot be decrypted (a rotated app key, say). */
    public static function unreadableConfig(): self
    {
        return new self((string) filament_solaris_trans('review.unreadable_config'));
    }

    /** A refine turn with no commented, non-excluded rows to send. */
    public static function nothingToRefine(): self
    {
        return new self((string) filament_solaris_trans('review.nothing_to_refine'));
    }

    /** A turn applying a message to all rows (spec 64) without a message, or without a non-excluded row to send. */
    public static function nothingToApply(): self
    {
        return new self((string) filament_solaris_trans('review.nothing_to_apply'));
    }
}
