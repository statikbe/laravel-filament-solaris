<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

return new class extends Migration
{
    public function up(): void
    {
        $runs = FilamentSolaris::config()->getBatchRunsTable();

        if (! Schema::hasTable($runs) || Schema::hasColumn($runs, 'conversation_id')) {
            return;
        }

        Schema::table($runs, function (Blueprint $table) {
            $table->string('conversation_id')->nullable()->index()->after('bus_batch_id');
        });
    }

    public function down(): void
    {
        $runs = FilamentSolaris::config()->getBatchRunsTable();

        if (! Schema::hasTable($runs) || ! Schema::hasColumn($runs, 'conversation_id')) {
            return;
        }

        Schema::table($runs, function (Blueprint $table) {
            $table->dropIndex(['conversation_id']);
            $table->dropColumn('conversation_id');
        });
    }
};
