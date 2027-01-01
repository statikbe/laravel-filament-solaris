<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class WordExample extends Model
{
    public $timestamps = false;

    protected $table = 'word_examples';

    protected $guarded = [];
}
