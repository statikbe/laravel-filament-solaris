<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class WordCategory extends Model
{
    public $timestamps = false;

    protected $table = 'word_categories';

    protected $guarded = [];
}
