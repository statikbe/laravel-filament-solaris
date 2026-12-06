<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/** A Filament tenant for the review page tests (spec 60). */
class ReviewTeam extends Model
{
    protected $table = 'review_teams';

    protected $guarded = [];

    public $timestamps = false;
}
