<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

/**
 * `is_error` marks a problem whose reason is a caught exception's message
 * (spec 60): the review page shows a generic text for it. The create stub has
 * the column for fresh installs; this one adds it on upgrade and is a no-op
 * when it exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $problems = FilamentSolaris::config()->getBatchProblemsTable();

        if (! Schema::hasTable($problems) || Schema::hasColumn($problems, 'is_error')) {
            return;
        }

        Schema::table($problems, function (Blueprint $table) {
            $table->boolean('is_error')->default(false)->after('reason');
        });
    }

    public function down(): void
    {
        $problems = FilamentSolaris::config()->getBatchProblemsTable();

        if (! Schema::hasTable($problems) || ! Schema::hasColumn($problems, 'is_error')) {
            return;
        }

        Schema::table($problems, function (Blueprint $table) {
            $table->dropColumn('is_error');
        });
    }
};
