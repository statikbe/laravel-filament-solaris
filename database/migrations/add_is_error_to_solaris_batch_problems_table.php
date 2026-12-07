<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        // Backfill the rows recorded before the flag, by the prefixes the package
        // gives an exception's message (a bare message cannot be told apart).
        DB::table($problems)
            ->where(function ($query) {
                $query->where('type', 'hook_error');

                foreach (self::ERROR_PREFIXES as $prefix) {
                    $query->orWhere('reason', 'like', $prefix.'%');
                }
            })
            ->update(['is_error' => true]);
    }

    private const ERROR_PREFIXES = [
        'job failed: ',
        'AI call error: ',
        'AI response error: ',
        'attachments error: ',
        'write error: ',
        'staging error: ',
        'handler error: ',
        'row hook error: ',
        'chunk hook error: ',
    ];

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
