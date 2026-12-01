<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class UuidSubject extends Model
{
    use HasUuids;

    protected $table = 'uuid_subjects';

    protected $guarded = [];
}
