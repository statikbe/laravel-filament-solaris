<?php

namespace Statikbe\FilamentSolaris\Enums;

enum BatchRunStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';

    /** A queued staging run (spec 60): its rows are being generated into the staged records table; `Staged` once ready. */
    case Staging = 'staging';

    /** Generated rows wait in the staged records table for review (spec 59). */
    case Staged = 'staged';

    /** A staged run the user discarded: nothing was written. */
    case Discarded = 'discarded';
}
