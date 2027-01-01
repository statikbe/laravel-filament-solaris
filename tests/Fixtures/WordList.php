<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WordList extends Model
{
    public $timestamps = false;

    protected $table = 'word_lists';

    protected $guarded = [];

    /** @return HasMany<Word, $this> */
    public function words(): HasMany
    {
        return $this->hasMany(Word::class, 'list_id');
    }

    /** @return BelongsTo<WordCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(WordCategory::class);
    }
}
