<?php

namespace Statikbe\FilamentSolaris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

/**
 * @property string $batch_run_id
 * @property string $type
 * @property ?string $identifier
 * @property string $reason
 * @property ?array<string, mixed> $input
 */
class SolarisBatchProblem extends Model
{
    /**
     * Reason prefixes of failures recorded from a caught exception: the rest of
     * the reason is the exception's message, which may carry internals (SQL,
     * paths, hosts). AI `failed[]` reasons have none — they are content.
     */
    public const ERROR_REASON_PREFIXES = [
        'job failed: ',
        'AI call error: ',
        'attachments error: ',
        'write error: ',
        'staging error: ',
        'handler error: ',
        'row hook error: ',
        'chunk hook error: ',
    ];

    protected $guarded = [];

    protected $casts = [
        'input' => 'array',
    ];

    public function getTable(): string
    {
        return FilamentSolaris::config()->getBatchProblemsTable();
    }

    /** Whether this problem was recorded from an exception (a hook error, or a reason with an {@see self::ERROR_REASON_PREFIXES} prefix). */
    public function isError(): bool
    {
        return $this->type === 'hook_error' || Str::startsWith($this->reason, self::ERROR_REASON_PREFIXES);
    }

    /**
     * The reason to show on a page other users may see (spec 60's review page):
     * an exception's message is replaced by a generic one unless `app.debug`
     * is on; the failure report and the logs keep the detail. AI reasons are
     * shown as recorded.
     */
    public function displayReason(): string
    {
        if (! $this->isError() || config('app.debug')) {
            return $this->reason;
        }

        return (string) filament_solaris_trans('reviews.page.problem_error');
    }

    public function batchRun(): BelongsTo
    {
        return $this->belongsTo(SolarisBatchRun::class, 'batch_run_id');
    }
}
