<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

/**
 * `metadata` holds a staged row's per-field metadata (spec 61): field => keys,
 * null without ->fieldMetadata() and on failed rows. The create stub has the
 * column for fresh installs; this one adds it on upgrade and is a no-op when it
 * exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $staged = FilamentSolaris::config()->getBatchStagedRecordsTable();

        if (! Schema::hasTable($staged) || Schema::hasColumn($staged, 'metadata')) {
            return;
        }

        Schema::table($staged, function (Blueprint $table) {
            $table->json('metadata')->nullable()->after('proposed');
        });
    }

    public function down(): void
    {
        $staged = FilamentSolaris::config()->getBatchStagedRecordsTable();

        if (! Schema::hasTable($staged) || ! Schema::hasColumn($staged, 'metadata')) {
            return;
        }

        Schema::table($staged, function (Blueprint $table) {
            $table->dropColumn('metadata');
        });
    }
};
