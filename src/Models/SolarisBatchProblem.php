<?php

namespace Statikbe\FilamentSolaris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\Concerns\HasDisplayReason;

/**
 * @property string $batch_run_id
 * @property string $type
 * @property ?string $identifier
 * @property string $reason
 * @property bool $is_error the reason is a caught exception's message ({@see HasDisplayReason})
 * @property ?array<string, mixed> $input
 */
class SolarisBatchProblem extends Model
{
    use HasDisplayReason;

    protected $guarded = [];

    protected $attributes = [
        'is_error' => false,
    ];

    protected $casts = [
        'input' => 'array',
        'is_error' => 'boolean',
    ];

    public function getTable(): string
    {
        return FilamentSolaris::config()->getBatchProblemsTable();
    }

    public function batchRun(): BelongsTo
    {
        return $this->belongsTo(SolarisBatchRun::class, 'batch_run_id');
    }
}
