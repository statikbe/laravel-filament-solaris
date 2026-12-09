<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(FilamentSolaris::config()->getBatchStagedRecordsTable(), function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignUuid('batch_run_id')
                ->constrained(FilamentSolaris::config()->getBatchRunsTable())
                ->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->json('source')->nullable();
            // The source model's identity, set only by the staging writer for a model row (never from row data).
            $table->string('source_type')->nullable();
            $table->string('source_key')->nullable();
            $table->json('proposed')->nullable();
            $table->json('metadata')->nullable(); // per-field metadata (spec 61)
            $table->json('edited_fields')->nullable(); // the fields a reviewer set by hand (spec 63)
            $table->string('status')->default('ready');
            $table->text('reason')->nullable();
            $table->boolean('is_error')->default(false); // the reason is a caught exception's message
            $table->text('draft_comment')->nullable();
            $table->json('comments')->nullable();
            $table->json('edits')->nullable(); // hand edits: who, when, old → new (spec 63)
            $table->unsignedInteger('changed_in_turn')->nullable();
            $table->timestamps();

            $table->index(['batch_run_id', 'position']);
            $table->index(['batch_run_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(FilamentSolaris::config()->getBatchStagedRecordsTable());
    }
};
