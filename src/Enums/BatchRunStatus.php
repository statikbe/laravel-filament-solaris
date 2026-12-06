<?php

namespace Statikbe\FilamentSolaris\Enums;

enum BatchRunStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';

    /** Generated rows wait in the staged records table for review (spec 59). */
    case Staged = 'staged';

    /** A staged run the user discarded: nothing was written. */
    case Discarded = 'discarded';
}
