<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

/**
 * `edited_fields` lists the fields of a staged row a reviewer set by hand
 * (spec 63): they get an Edited badge, are kept on refine turns, and their
 * edits are in the row's history. The create stub has the column for fresh
 * installs; this one adds it on upgrade and is a no-op when it exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $staged = FilamentSolaris::config()->getBatchStagedRecordsTable();

        if (! Schema::hasTable($staged) || Schema::hasColumn($staged, 'edited_fields')) {
            return;
        }

        Schema::table($staged, function (Blueprint $table) {
            $table->json('edited_fields')->nullable()->after('metadata');
        });
    }

    public function down(): void
    {
        $staged = FilamentSolaris::config()->getBatchStagedRecordsTable();

        if (! Schema::hasTable($staged) || ! Schema::hasColumn($staged, 'edited_fields')) {
            return;
        }

        Schema::table($staged, function (Blueprint $table) {
            $table->dropColumn('edited_fields');
        });
    }
};
