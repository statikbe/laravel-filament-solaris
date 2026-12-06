<?php

namespace Statikbe\FilamentSolaris\Enums;

/**
 * Review state of one staged row (spec 59). On approve, `Ready` rows are written,
 * `Failed` rows are reported as failures and `Excluded` rows are skipped.
 */
enum StagedRecordStatus: string
{
    case Ready = 'ready';
    case Failed = 'failed';
    case Excluded = 'excluded';
}
