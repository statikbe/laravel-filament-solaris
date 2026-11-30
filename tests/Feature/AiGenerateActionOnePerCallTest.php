<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\StoredDocument;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\GenerateFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    AiGenerateActionFake::reset();
    RecordingRowHandler::reset();
    GenerateFormComponent::$handled = [];
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    AiGenerateActionFake::reset();
    GenerateFormComponent::$handled = [];
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

it('runs the invoice scenario inline with a closure handler', function () {
    AiGenerateAction::fakeEach([
        ['account' => '6000', 'amount' => 10],
        ['account' => '6100', 'amount' => 20],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('proposeBookings');

    AiGenerateAction::assertCalledTimes(2);
    AiGenerateAction::assertCalledWithBatch(fn (array $batch) => $batch === [['path' => 'invoices/b.pdf']]);
    // Run-level files first, then the row's own document.
    AiGenerateAction::assertCalledWithAttachments(fn (array $files) => count($files) === 2
        && $files[0] instanceof Document
        && $files[1] instanceof StoredDocument && $files[1]->path === 'invoices/a.pdf');

    $handled = GenerateFormComponent::$handled;

    expect($handled)->toHaveCount(2)
        ->and($handled[0])->toBeInstanceOf(RowResult::class)
        ->and($handled[0]->output)->toBe(['account' => '6000', 'amount' => 10])
        ->and($handled[0]->source)->toBe(['path' => 'invoices/a.pdf'])
        ->and($handled[0]->attachments)->toHaveCount(1)
        ->and($handled[0]->attachments[0]->path)->toBe('invoices/a.pdf')
        ->and($handled[1]->index)->toBe(1)
        ->and($handled[1]->output)->toBe(['account' => '6100', 'amount' => 20])
        ->and($handled[1]->attachments[0]->path)->toBe('invoices/b.pdf');
});

it('runs the invoice scenario queued with a class handler', function () {
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
    config()->set('queue.default', 'sync');

    AiGenerateAction::fakeEach([
        ['account' => '6000', 'amount' => 10],
        ['account' => '6100', 'amount' => 20],
        ['account' => '6200', 'amount' => 30],
    ]);

    Livewire::test(GenerateFormComponent::class)->callAction('queuedProposeBookings');

    AiGenerateAction::assertCalledTimes(3);

    $received = RecordingRowHandler::$received;

    expect($received)->toHaveCount(3)
        ->and(array_map(fn (RowResult $row) => $row->index, $received))->toBe([0, 1, 2])
        ->and($received[2]->output)->toBe(['account' => '6200', 'amount' => 30])
        ->and($received[2]->source)->toBe(['path' => 'invoices/c.pdf'])
        ->and($received[2]->attachments)->toHaveCount(1)
        ->and($received[2]->attachments[0]->path)->toBe('invoices/c.pdf')
        ->and(SolarisBatchRun::sole()->total)->toBe(3);
});

it('injects source and userInput into rowAttachments', function () {
    AiGenerateAction::fakeEach([['plausible' => true], ['plausible' => false]]);

    Livewire::test(GenerateFormComponent::class)
        ->callAction('rowAttachmentsInjections', data: ['note' => 'check units']);

    $handled = GenerateFormComponent::$handled;

    expect($handled)->toHaveCount(2)
        ->and($handled[0]['source'])->toBe(['label' => 'A'])
        ->and($handled[1]['source'])->toBe(['label' => 'B'])
        ->and($handled[0]['userInput'])->toMatchArray(['note' => 'check units']);

    // A single File returned by the closure is wrapped.
    AiGenerateAction::assertCalledWithAttachments(fn (array $files) => count($files) === 1 && $files[0] instanceof Document);
});

it('works with createRecords', function () {
    AiGenerateAction::fakeEach([['name' => 'A'], ['name' => 'B']]);

    Livewire::test(GenerateFormComponent::class)->callAction('onePerCallCreate');

    AiGenerateAction::assertCalledTimes(2);

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B']);
});

it('evaluates a closure-gated onePerCall with userInput', function (string $note, int $calls) {
    AiGenerateAction::fakeEach([
        ['plausible' => true],
        ['plausible' => false],
    ]);

    // Batched mode would receive the first fake as a records envelope (none) → no rows handled.
    Livewire::test(GenerateFormComponent::class)
        ->callAction('closureOnePerCall', data: ['note' => $note]);

    AiGenerateAction::assertCalledTimes($calls);
})->with([
    'per row' => ['each', 2],
    'batched' => ['batch', 1],
]);

it('fails each row on a simulated AI error without stopping the run', function () {
    AiGenerateAction::fakeError('provider down');

    Livewire::test(GenerateFormComponent::class)->callAction('proposeBookings');

    AiGenerateAction::assertCalledTimes(2);

    expect(GenerateFormComponent::$handled)->toBe([]);
});

it('rejects onePerCall with batchSize', function () {
    AiGenerateAction::fake([]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('onePerCallWithBatchSize'))
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->onePerCall() and ->batchSize() are mutually exclusive.');
});

it('rejects onePerCall without sourceRecords', function () {
    AiGenerateAction::fake([]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('onePerCallWithoutSource'))
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->onePerCall() needs ->sourceRecords().');
});

it('rejects rowAttachments without onePerCall', function () {
    AiGenerateAction::fake([]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('rowAttachmentsWithoutOnePerCall'))
        ->toThrow(RuntimeException::class, 'AiGenerateAction ->rowAttachments() needs ->onePerCall().');
});

it('rejects a $row parameter on rowAttachments with its own message', function () {
    AiGenerateAction::fake([]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('rowAttachmentsRowParam'))
        ->toThrow(LogicException::class, 'AiGenerateAction ->rowAttachments() closures receive $source (the source row) and $userInput, not $row.');
});

it('propagates a prompt that throws on the fake per-row path', function () {
    AiGenerateAction::fakeEach([['plausible' => true], ['plausible' => true]]);

    expect(fn () => Livewire::test(GenerateFormComponent::class)->callAction('onePerCallThrowingPrompt'))
        ->toThrow(RuntimeException::class, 'bad prompt');

    expect(GenerateFormComponent::$handled)->toHaveCount(1);
});

describe('queued notifications', function () {
    beforeEach(function () {
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
            $migration = include $file;
            $migration->down();
            $migration->up();
        }
        config()->set('queue.batching.database', config('database.default'));
        if (! Schema::hasTable('job_batches')) {
            foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
                (include $file)->up();
            }
        }
        Bus::fake();
    });

    it('sends the queued-started notification when rows are dispatched', function () {
        Livewire::test(GenerateFormComponent::class)
            ->callAction('queuedProposeBookings')
            ->assertNotified(filament_solaris_trans('notifications.batch_queued'));
    });

    it('skips the queued-started notification when every row fails at dispatch', function () {
        Livewire::test(GenerateFormComponent::class)
            ->callAction('queuedAllRowsFailAtDispatch')
            ->assertNotNotified(filament_solaris_trans('notifications.batch_queued'));

        expect(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Completed);
    });
});
