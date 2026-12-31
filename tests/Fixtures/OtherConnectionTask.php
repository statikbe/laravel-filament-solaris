<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A model whose table is not on the default connection. */
class OtherConnectionTask extends Model
{
    protected $connection = 'other';

    protected $table = 'other_connection_tasks';

    protected $fillable = ['title'];

    public static function createTable(): void
    {
        config()->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:']);

        Schema::connection('other')->create('other_connection_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->integer('project_id');
            $table->timestamps();
        });
    }
}
