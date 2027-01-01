<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Word extends Model
{
    public $timestamps = false;

    protected $table = 'words';

    protected $guarded = [];

    /** @return HasMany<WordExample, $this> */
    public function examples(): HasMany
    {
        return $this->hasMany(WordExample::class, 'word_id');
    }

    /** @return BelongsTo<WordCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(WordCategory::class);
    }
}
