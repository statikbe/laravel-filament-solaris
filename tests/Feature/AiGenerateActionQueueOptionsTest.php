<?php

use Filament\Facades\Filament;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\QueueOptionsFormComponent;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    AiGenerateActionFake::reset();
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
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
    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    AiGenerateActionFake::reset();
    QueueOptionsFormComponent::$configure = null;
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
    (function () {
        unset($this->plugins['filament-solaris']);
    })->call(Filament::getPanel('admin'));
});

function runQueueOptionsAction(Closure $configure, array $arguments = []): PendingBatch
{
    QueueOptionsFormComponent::$configure = $configure;

    Livewire::test(QueueOptionsFormComponent::class)->callAction('queueOptions', data: $arguments);

    $found = null;
    Bus::assertBatched(function ($batch) use (&$found): bool {
        $found = $batch;

        return true;
    });

    return $found;
}

it('puts a queued action run on the chosen queue and connection', function () {
    Bus::fake();

    $batch = runQueueOptionsAction(fn (AiGenerateAction $a) => $a->queued()->queue('ai')->queueConnection('redis'));

    $job = $batch->jobs->first();

    expect($batch->queue())->toBe('ai')
        ->and($batch->connection())->toBe('redis')
        ->and($job)->toBeInstanceOf(ProcessChunkJob::class)
        ->and($job->queue)->toBe('ai')
        ->and($job->connection)->toBe('redis');
});

it('evaluates queue options with userInput', function () {
    Bus::fake();

    $batch = runQueueOptionsAction(fn (AiGenerateAction $a) => $a->queued()
        ->queue(fn (array $userInput) => 'lane-'.$userInput['lane'])
        ->queueConnection(fn (array $userInput) => 'conn-'.$userInput['lane'])
        ->throttle(fn (array $userInput) => (int) $userInput['lane'], 'k'),
        ['lane' => '7']);

    $job = $batch->jobs->first();

    expect($batch->queue())->toBe('lane-7')
        ->and($batch->connection())->toBe('conn-7')
        ->and($job->config->throttlePerMinute)->toBe(7)
        ->and($job->config->throttleKey)->toBe('k');
});

it('throttles a queued action run', function () {
    Bus::fake();

    $batch = runQueueOptionsAction(fn (AiGenerateAction $a) => $a->queued()->throttle(30, 'shared'));

    $job = $batch->jobs->first();

    expect($job->config->throttlePerMinute)->toBe(30)
        ->and($job->config->throttleKey)->toBe('shared');
});

it('ignores queue options on an inline run', function () {
    AiGenerateAction::fakeEach([['name' => 'x']]);
    Bus::fake();
    QueueOptionsFormComponent::$configure = fn (AiGenerateAction $a) => $a->queue('ai')->queueConnection('redis')->throttle(5);

    Livewire::test(QueueOptionsFormComponent::class)->callAction('queueOptions');

    Bus::assertNothingBatched();
});

it('prefers the action over the plugin over config', function () {
    Bus::fake();
    config()->set('filament-solaris.batch_tracking.queue.name', 'cfg');
    config()->set('filament-solaris.batch_tracking.queue.connection', 'cfg-conn');
    Filament::getCurrentPanel()->plugin(FilamentSolarisPlugin::make()->queue('panel')->queueConnection('panel-conn'));

    $batch = runQueueOptionsAction(fn (AiGenerateAction $a) => $a->queued()->queue('mine'));

    // Action wins the queue; the connection it did not set falls to the plugin over config.
    expect($batch->queue())->toBe('mine')
        ->and($batch->connection())->toBe('panel-conn');
});

it('treats a queue option closure returning null as not set', function () {
    Bus::fake();
    config()->set('filament-solaris.batch_tracking.queue.name', 'cfg');
    config()->set('filament-solaris.batch_tracking.queue.connection', 'cfg-conn');

    $batch = runQueueOptionsAction(fn (AiGenerateAction $a) => $a->queued()
        ->queue(fn () => null)
        ->queueConnection(fn () => null)
        ->throttle(fn () => null));

    expect($batch->queue())->toBe('cfg')
        ->and($batch->connection())->toBe('cfg-conn')
        ->and($batch->jobs->first()->config->throttlePerMinute)->toBeNull();
});
