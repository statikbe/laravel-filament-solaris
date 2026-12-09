<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

/**
 * Hand edits of a staged row (spec 63): `edited_fields` lists the fields a
 * reviewer set (Edited badge, kept on refine turns); `edits` is their history
 * (who, when, old → new), next to the sent comments in `comments`. The create
 * stub has both columns for fresh installs; this one adds each on upgrade and
 * skips one that exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $staged = FilamentSolaris::config()->getBatchStagedRecordsTable();

        if (! Schema::hasTable($staged)) {
            return;
        }

        if (! Schema::hasColumn($staged, 'edited_fields')) {
            Schema::table($staged, function (Blueprint $table) {
                $table->json('edited_fields')->nullable()->after('metadata');
            });
        }

        if (! Schema::hasColumn($staged, 'edits')) {
            Schema::table($staged, function (Blueprint $table) {
                $table->json('edits')->nullable()->after('comments');
            });
        }
    }

    public function down(): void
    {
        $staged = FilamentSolaris::config()->getBatchStagedRecordsTable();

        if (! Schema::hasTable($staged)) {
            return;
        }

        foreach (['edits', 'edited_fields'] as $column) {
            if (Schema::hasColumn($staged, $column)) {
                Schema::table($staged, function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
