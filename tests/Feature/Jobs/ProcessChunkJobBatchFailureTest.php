<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGeneratorFake::reset();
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
    AiGeneratorFake::reset();
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

it('records a failing last job\'s rows before the run is finalised', function () {
    Event::fake([SolarisBatchCompleted::class]);
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    // The run's counter update fails once (a database outage outside the AI call), so handle() throws.
    $crashed = false;
    DB::listen(function (QueryExecuted $query) use (&$crashed) {
        if (! $crashed && str_starts_with($query->sql, 'update "solaris_batch_runs" set "succeeded"')) {
            $crashed = true;

            throw new RuntimeException('database down');
        }
    });

    $generator = AiGenerator::make()
        ->eventSource('batch-fail')
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records());

    try {
        $generator->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));
    } catch (RuntimeException) {
        // The sync queue rethrows the job's exception after its batch bookkeeping.
    }

    // Only what the finaliser saw: on sync the job runs inside Batch::add()'s transaction, so its throw rolls the rows back.
    expect($crashed)->toBeTrue();
    expect(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->failed)->toBe(2);
    Event::assertDispatched(SolarisBatchCompleted::class, fn (SolarisBatchCompleted $e) => $e->failed === 2);
});
