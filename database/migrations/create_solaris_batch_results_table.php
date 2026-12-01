<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(FilamentSolaris::config()->getBatchResultsTable(), function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignUuid('batch_run_id')
                ->constrained(FilamentSolaris::config()->getBatchRunsTable())
                ->cascadeOnDelete();
            $table->unsignedInteger('index');
            $table->string('key')->nullable();
            $table->json('value')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->timestamps();

            $table->index(['batch_run_id', 'index']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(FilamentSolaris::config()->getBatchResultsTable());
    }
};
