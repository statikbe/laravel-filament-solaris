<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Statikbe\FilamentSolaris\Support\SolarisNotification;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/* Spec 71: a failed run tells its user why, and the developer finds the error in the log. */

const GENERAL_REASON = 'Something went wrong. Please try again, or contact your administrator.';

class FixedCompletionMessage implements CompletionMessage
{
    public function message(BatchSummary $summary, array $results): ?string
    {
        return 'My title';
    }
}

beforeEach(function () {
    Sleep::fake();
    RecordingHandler::$received = [];
    StagedRunReviewUrl::resolveUsing(null);

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });

    $laravel = dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations';
    foreach (['job_batches' => '/*_create_jobs_table.php', 'users' => '/*_create_users_table.php', 'notifications' => '/notifications/*_create_notifications_table.php'] as $table => $pattern) {
        if (! Schema::hasTable($table)) {
            foreach (glob($laravel.$pattern) as $file) {
                (include $file)->up();
            }
        }
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require dirname(__DIR__, 2).'/vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('auth.providers.users.model', NotifiableUser::class);
    config()->set('filament-solaris.batch_tracking.completion.notify', true);

    $this->user = NotifiableUser::query()->forceCreate(['name' => 'Ann', 'email' => uniqid().'@example.test', 'password' => 'x']);
});

afterEach(function () {
    AiGeneratorFake::reset();
    SeedCategory::flushEventListeners();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** @param  array<int, string>  $rows  one call each; none = from scratch */
function reasonGenerator(array $rows = ['a', 'b']): AiGenerator
{
    return AiGenerator::make()->prompt('Describe.')->eventSource('import')
        ->forModel(SeedCategory::class)->only(['name'])
        ->forUser(test()->user)
        ->inputRows($rows === [] ? Rows::extract() : Rows::from(array_map(fn (string $name): array => ['name' => $name], $rows))->perCall(1))
        ->resultsTo(Create::records());
}

/** Answer each row with itself, or throw what `$failures` has for it. @param array<string, Throwable> $failures */
function failRows(array $failures): void
{
    EchoGeneratorFake::using(function (array $rows) use ($failures): array {
        $name = $rows[0]['name'] ?? 'scratch';

        return isset($failures[$name]) ? throw $failures[$name] : ['records' => [['_index' => 0, 'name' => $name]], 'failed' => []];
    });
}

/** @return array{0: string, 1: ?string} the last notification's title and text */
function lastTold(): array
{
    $data = test()->user->fresh()->notifications()->reorder('rowid')->get()->last()->data;

    return [$data['title'], $data['body']];
}

/** A queued run that tells its user how it ended, as an action's does. */
function notifying(): Queued
{
    return Queued::make()->onCompletion([NotifyOnBatchCompletion::class]);
}

function slow(): Throwable
{
    return ProviderConnectionException::forProvider('anthropic', 0, new ConnectionException('cURL error 28: timed out at 10.0.0.7'));
}

// ── What the user reads ──────────────────────────────────────────

it('says why every row failed', function (Closure $error, string $text, string $method) {
    Exceptions::fake();
    failRows(['a' => $error(), 'b' => $error()]);

    $method === 'inline'
        ? reasonGenerator()->runInline(Inline::make()->track()->onCompletion([NotifyOnBatchCompletion::class]))
        : reasonGenerator()->{$method}(notifying());

    expect(lastTold()[1])->toBe($text);
})->with([
    'rate limit' => [fn () => RateLimitedException::forProvider('x'), 'Too many AI requests. Please wait a moment.'],
    'overloaded' => [fn () => ProviderOverloadedException::forProvider('x'), 'The AI service is currently overloaded. Please try again.'],
    'timeout' => [fn () => slow(), 'The AI service took too long to answer. Please try again.'],
    'credits' => [fn () => InsufficientCreditsException::forProvider('x'), 'The AI service isn&#039;t available. Contact your administrator.'],
    'unknown' => [fn () => new LogicException('SQLSTATE secret'), GENERAL_REASON],
])->with(['inline', 'runQueued', 'stageQueued']);

it('shows a rejected row\'s reason as written, escaped, and hides a write error', function (Throwable $error, string $text, string $method) {
    failRows([]);
    SeedCategory::creating(fn () => throw $error);

    if ($method === 'approve') {
        $run = reasonGenerator(['a'])->stageQueued(notifying())->refresh();
        reasonGenerator(['a'])->commit($run);
    } else {
        reasonGenerator(['a'])->runQueued(notifying());
    }

    expect(lastTold()[1])->toBe($text);
})->with([
    'rejected' => [fn () => RowRejected::because('<b>Ann</b> exists already.'), '&lt;b&gt;Ann&lt;/b&gt; exists already.'],
    'write error' => [fn () => new RuntimeException('SQLSTATE[23000] secret'), GENERAL_REASON],
])->with(['runQueued', 'approve']);

it('says that there are several reasons', function () {
    failRows(['a' => slow(), 'b' => RateLimitedException::forProvider('x')]);

    reasonGenerator(['a', 'b', 'c'])->runQueued(notifying());

    expect(lastTold())->toBe(['Processed 1 records, 2 failed.', 'Rows failed for different reasons.']);
});

it('leaves the counts out of the title without source rows', function (string $method, string $title) {
    failRows(['scratch' => slow()]);

    reasonGenerator([])->{$method}(notifying());

    expect(lastTold())->toBe([$title, 'The AI service took too long to answer. Please try again.']);
})->with([['runQueued', 'The run failed.'], ['stageQueued', 'Preparing the review failed.']]);

it('keeps the counts of a source whose size was not known', function () {
    $run = SolarisBatchRun::start('import', (string) $this->user->id, null, null, [], [NotifyOnBatchCompletion::class], false, false, null);
    $run->update(['succeeded' => 3, 'failed' => 2]);

    (new FinalizeRun($run->id, 'import', hasFailures: true))->handle();

    expect(lastTold()[0])->toBe('The batch run failed — 2 of 5 records were not processed.');
});

it('keeps the reason under a title of your own, and gives it to completion handlers', function () {
    failRows(['a' => slow()]);

    reasonGenerator(['a'])->runQueued(notifying()->completionMessage(FixedCompletionMessage::class));
    expect(lastTold())->toBe(['My title', 'The AI service took too long to answer. Please try again.']);

    reasonGenerator(['a', 'b'])->runQueued(Queued::make()->onCompletion([RecordingHandler::class]));
    expect(RecordingHandler::$received[0]->failureReason)->toBe('The AI service took too long to answer. Please try again.');
});

it('has no reason when nothing failed', function () {
    failRows([]);

    expect(reasonGenerator()->runInline()->failureReason)->toBeNull();
    reasonGenerator()->runQueued(notifying());
    expect(lastTold())->toBe(['Processed 2 records.', null]);
});

it('tells the general reason for a run from before the reasons were kept', function () {
    $run = SolarisBatchRun::start('import', (string) $this->user->id, null, 2, [], [NotifyOnBatchCompletion::class], false, false, null);
    $run->update(['failed' => 2]);
    Log::spy();

    (new FinalizeRun($run->id, 'import', hasFailures: true))->handle();

    expect(lastTold()[1])->toBe(GENERAL_REASON);
    Log::shouldNotHaveReceived('warning');
});

// ── Approve ──────────────────────────────────────────────────────

it('carries the reasons of rows that failed while staging to the approve, without logging them again', function (string $method) {
    Exceptions::fake();
    failRows(['a' => InsufficientCreditsException::forProvider('x')]);
    $run = reasonGenerator()->{$method}($method === 'stageQueued' ? notifying() : Inline::make()->onCompletion([NotifyOnBatchCompletion::class]))->refresh();
    Exceptions::assertReportedCount(1);
    Log::spy();

    reasonGenerator()->commit($run);

    expect(lastTold())->toBe(['Processed 1 records, 1 failed.', 'The AI service isn&#039;t available. Contact your administrator.'])
        ->and(SeedCategory::count())->toBe(1);
    Exceptions::assertReportedCount(1);
    Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'queued run') || str_contains($message, 'no user-facing'));
})->with(['stageInline', 'stageQueued']);

it('forgets the reason of a row that was dealt with in the review', function () {
    failRows(['a' => slow()]);
    $run = reasonGenerator()->stageInline();
    $run->stagedRecords()->where('status', StagedRecordStatus::Failed)->sole()
        ->update(['status' => StagedRecordStatus::Ready, 'proposed' => ['name' => 'A'], 'reason' => null, 'is_error' => false]);
    SeedCategory::creating(fn (SeedCategory $c) => $c->name === 'A' ? throw RowRejected::because('Exists.') : null);

    expect(reasonGenerator()->commit($run)->failureReason)->toBe('Exists.');
});

it('knows the AI\'s own reason from a comment turn', function () {
    failRows([]);
    $run = reasonGenerator(['a'])->stageInline();
    $row = $run->stagedRecords()->sole();
    $row->update(['draft_comment' => 'Look again.']);
    AiGeneratorFake::reset();
    AiGenerator::fake(['records' => [], 'failed' => [['identifier' => $row->id, 'reason' => 'Unreadable.']]]);

    $run = reasonGenerator(['a'])->refine($run);

    expect(reasonGenerator(['a'])->commit($run)->failureReason)->toBe('Unreadable.');
});

it('keeps what a comment turn told before it broke off, and knows an incomplete answer', function () {
    failRows([]);
    $run = reasonGenerator(['a', 'b'])->stageInline();
    $run->stagedRecords()->update(['draft_comment' => 'Look again.']);
    $run->stagedRecords()->where('position', 0)->update(['proposed' => null, 'status' => 'failed', 'reason' => 'x']);
    AiGeneratorFake::reset();
    EchoGeneratorFake::using(fn (array $rows): array => isset($rows[0]['name'])
        ? throw new RuntimeException('down')
        : ['records' => [['_row' => $rows[0]['_row']]], 'failed' => []]);

    expect(fn () => reasonGenerator(['a', 'b'])->refine($run))->toThrow(AiException::class);

    expect(reasonGenerator(['a', 'b'])->commit($run->fresh())->failureReason)
        ->toBe('The AI didn\'t return a complete answer. Please try again.');
});

it('keeps the reason when an inline staging is not worth reviewing', function () {
    failRows(['a' => slow()]);

    try {
        reasonGenerator(['a'])->stageInline();
    } catch (BatchGenerationException $e) {
    }

    expect(SolarisNotification::aiErrorText(new AiException('x', 0, $e), 'import'))->toBe('The AI service took too long to answer. Please try again.')
        ->and(SolarisBatchRun::sole()->status)->toBe(BatchRunStatus::Failed);
});

// ── The log ──────────────────────────────────────────────────────

it('logs a queued run once, with the real errors', function (string $method) {
    Log::spy();
    failRows(array_fill_keys(['a', 'b', 'c'], slow()));

    $run = reasonGenerator(['a', 'b', 'c', 'd'])->{$method}();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === "FilamentSolaris: records failed in queued run {$run->id} of [import]."
        && $context['failed'] === 3
        && $context['reasons'] === [['kind' => 'timeout', 'exception' => ProviderConnectionException::class, 'reason' => 'Could not connect to AI provider [anthropic].']])->once();
})->with(['runQueued', 'stageQueued']);

it('logs an error that has no text yet, with its class', function (string $method) {
    Log::spy();
    failRows(['a' => new DomainException('odd'), 'b' => new DomainException('odder')]);

    $method === 'runInline' ? reasonGenerator()->runInline() : reasonGenerator(['a', 'b', 'c'])->{$method}();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'FilamentSolaris: no user-facing reason for DomainException; the general text was shown.'
        && $context['action'] === 'import' && $context['message'] === 'odd')->once();
})->with(['runInline', 'runQueued', 'stageInline', 'stageQueued']);

it('does not log a write error as one without a text', function () {
    Log::spy();
    failRows([]);
    SeedCategory::creating(fn () => throw new RuntimeException('SQLSTATE'));

    reasonGenerator(['a'])->runQueued();

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'no user-facing'));
});

it('reports missing credits once per run, also with the failure log off', function (string $method) {
    config()->set('filament-solaris.failure_logging.enabled', false);
    Exceptions::fake();
    Log::spy();
    failRows(array_fill_keys(['a', 'b'], InsufficientCreditsException::forProvider('x')));

    reasonGenerator(['a', 'b', 'c'])->{$method}();

    Exceptions::assertReportedCount(1);
    Log::shouldNotHaveReceived('warning');
})->with(['runInline', 'runQueued', 'stageInline', 'stageQueued']);

it('still tells the user when the failure log cannot be written', function (string $method, string $title) {
    config()->set('logging.channels.broken', ['driver' => 'single', 'path' => '/dev/null/solaris.log']);
    config()->set('logging.default', 'broken');
    config()->set('filament-solaris.failure_logging.channel', 'broken');
    failRows(['a' => InsufficientCreditsException::forProvider('x'), 'b' => new DomainException('odd')]);

    reasonGenerator(['a', 'b', 'c'])->{$method}(notifying());

    expect(lastTold()[0])->toBe($title);
})->with([['runQueued', 'Processed 1 records, 2 failed.'], ['stageQueued', 'Your review is ready: 1 rows to review, 2 failed.']]);
