<?php

namespace Statikbe\FilamentSolaris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

/**
 * One collected result of a batch run (an array, scalar or null), optionally keyed
 * and optionally pointing at the record it belongs to.
 *
 * @property int $id
 * @property string $batch_run_id
 * @property int $index
 * @property ?string $key
 * @property mixed $value
 * @property ?string $subject_type
 * @property ?string $subject_id
 */
class SolarisBatchResult extends Model
{
    protected $guarded = [];

    protected $casts = [
        'index' => 'integer',
        'value' => 'json',
    ];

    public function getTable(): string
    {
        return FilamentSolaris::config()->getBatchResultsTable();
    }

    /** @return BelongsTo<SolarisBatchRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(SolarisBatchRun::class, 'batch_run_id');
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
