<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFakeException;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingHandler::$received = [];
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGenerateActionFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

it('records a failing last job\'s rows before the run is finalised', function () {
    Event::fake([SolarisBatchCompleted::class]);
    AiGenerateAction::fakeEach([]);   // exhausted: the AI call throws inside handle()

    $generator = AiGenerator::make()
        ->eventSource('batch-fail')
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records());

    try {
        $generator->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));
    } catch (AiGenerateActionFakeException) {
        // The sync queue rethrows the job's exception after its batch bookkeeping.
    }

    // Only what the finaliser saw: on sync the job runs inside Batch::add()'s transaction, so its throw rolls the rows back.
    expect(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->failed)->toBe(2);
    Event::assertDispatched(SolarisBatchCompleted::class, fn (SolarisBatchCompleted $e) => $e->failed === 2);
});
