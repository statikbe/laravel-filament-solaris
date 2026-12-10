<?php

use Filament\Notifications\Notification;
use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\Document;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Support\Batch\Handlers\NotifyOnBatchCompletion;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
    RecordingHandler::$received = [];

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    Schema::dropIfExists('users');
    Schema::create('users', function ($table) {
        $table->id();
        $table->timestamps();
    });

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('slug')->nullable();
        $table->text('description')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    AiGeneratorFake::reset();
    SeedCategory::flushEventListeners();
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function commitRowAt(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

function signInCommitUser(int $id): User
{
    $user = User::query()->find($id) ?? new User;
    $user->id = $id;
    $user->save();
    test()->actingAs($user);

    return $user;
}

/** Comment on the row at `$position` and refine it to `$fields`. */
function refineRowTo(AiGenerator $generator, SolarisBatchRun $run, int $position, array $fields): void
{
    $row = commitRowAt($run, $position);
    $row->addDraftComment('Change it');

    AiGenerator::fake(['records' => [['_row' => $row->id, ...$fields]], 'failed' => []]);

    $generator->refine($run);
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 */
function commitCreateGenerator(array $rows, ?Create $destination = null, int $perCall = 10): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from($rows)->perCall($perCall))
        ->resultsTo($destination ?? Create::records());
}

function commitVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

// ── Approve: each destination ────────────────────────────────────

it('writes the refined values on a create commit, skips excluded rows and reports the still-failed ones', function () {
    $generator = commitCreateGenerator([['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd']]);

    AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B'], ['_index' => 2, 'name' => 'C']],
        'failed' => [['identifier' => '3', 'reason' => 'not a category']],
    ]);
    $run = $generator->stageInline();

    refineRowTo($generator, $run, 0, ['name' => 'A refined']);
    commitRowAt($run, 2)->exclude();

    $summary = $generator->commit($run);
    $run->refresh();

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A refined', 'B'])
        ->and($summary)->toBeInstanceOf(BatchSummary::class)
        ->and($summary->runId)->toBe($run->id)
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(1)
        ->and($summary->status)->toBe(BatchRunStatus::Completed)
        ->and($summary->queued)->toBeFalse()
        ->and($run->status)->toBe(BatchRunStatus::Completed)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->succeeded)->toBe(2)
        ->and($run->failed)->toBe(1)
        ->and($run->stagedRecords()->count())->toBe(0)
        ->and(SolarisStagedRecord::query()->count())->toBe(0);

    $problem = SolarisBatchProblem::query()->sole();
    expect($problem->type)->toBe('failure')
        ->and($problem->identifier)->toBe('3')
        ->and($problem->reason)->toBe('not a category');
});

it('writes the refined values on an update commit through the re-fetched models', function () {
    $a = SeedCategory::create(['name' => 'a']);
    $b = SeedCategory::create(['name' => 'b']);

    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name']))
        ->resultsTo(Update::records());

    AiGenerator::fake(['records' => [['id' => $a->id, 'description' => 'about a'], ['id' => $b->id, 'description' => 'about b']], 'failed' => []]);
    $run = $generator->stageInline();

    refineRowTo($generator, $run, 1, ['description' => 'all about b']);

    $summary = $generator->commit($run);

    expect($a->fresh()->description)->toBe('about a')
        ->and($b->fresh()->description)->toBe('all about b')
        ->and($a->fresh()->name)->toBe('a')
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(0);
});

it('hands the refined output, the source model and the staged position to a per-row handler', function () {
    $a = SeedCategory::create(['name' => 'a']);
    $b = SeedCategory::create(['name' => 'b']);
    $c = SeedCategory::create(['name' => 'c']);
    $received = [];

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(commitVerdictSchema())
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name']))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }));

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok'], ['_index' => 2, 'verdict' => 'ok']], 'failed' => []]);
    $run = $generator->stageInline();

    refineRowTo($generator, $run, 2, ['verdict' => 'reconsidered']);
    commitRowAt($run, 0)->exclude();

    $summary = $generator->commit($run);

    expect($received)->toHaveCount(2)
        ->and($received[0]->output)->toBe(['verdict' => 'ok'])
        ->and($received[0]->source)->toBeInstanceOf(SeedCategory::class)
        ->and($received[0]->source->is($b))->toBeTrue()
        ->and($received[0]->index)->toBe(1)
        ->and($received[0]->key)->toBe($run->id.':1')
        ->and($received[0]->runId)->toBe($run->id)
        ->and($received[1]->output)->toBe(['verdict' => 'reconsidered'])
        ->and($received[1]->source->is($c))->toBeTrue()
        ->and($received[1]->index)->toBe(2)
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(0);
});

it('hands the refined chunks to a bulk handler', function () {
    $chunks = [];

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(commitVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Handle::bulk(function (array $rows) use (&$chunks): void {
            $chunks[] = array_map(fn (RowResult $row): array => [$row->index, $row->output['verdict'], $row->source], $rows);
        }));

    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'verdict' => 'ok-a'], ['_index' => 1, 'verdict' => 'ok-b']], 'failed' => []],
        ['records' => [['_index' => 0, 'verdict' => 'ok-c']], 'failed' => []],
    ]);
    $run = $generator->stageInline();

    refineRowTo($generator, $run, 1, ['verdict' => 'better-b']);

    $summary = $generator->commit($run);

    expect($chunks)->toBe([
        [[0, 'ok-a', ['name' => 'a']], [1, 'better-b', ['name' => 'b']]],
        [[2, 'ok-c', ['name' => 'c']]],
    ])
        ->and($summary->succeeded)->toBe(3);
});

it('writes the staged values as stored, without sanitizing them again', function () {
    $generator = commitCreateGenerator([['name' => 'a']])->sanitize(fn (string $value): string => $value.'!');

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();

    expect(commitRowAt($run, 0)->proposed)->toBe(['name' => 'A!']);

    $generator->commit($run);

    expect(SeedCategory::query()->sole()->name)->toBe('A!');
});

it('writes a from-scratch run with a null source', function () {
    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records());

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'Birds'], ['_index' => 1, 'name' => 'Fish']], 'failed' => []]);
    $run = $generator->stageInline();

    $summary = $generator->commit($run);

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['Birds', 'Fish'])
        ->and($summary->succeeded)->toBe(2);
});

it('resolves the per-row files again for a one-call-per-row handler', function () {
    $docs = ['a' => Document::fromString('doc a', 'text/plain'), 'b' => Document::fromString('doc b', 'text/plain')];
    $received = [];

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(commitVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])
            ->onePerCall()
            ->attachments(fn (array $row) => $docs[$row['name']]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row;
        }));

    EchoGeneratorFake::using(fn (array $rows): array => ['verdict' => 'ok-'.$rows[0]['name']]);
    $run = $generator->stageInline();

    $generator->commit($run);

    expect(array_map(fn (RowResult $row): array => $row->attachments, $received))->toBe([[$docs['a']], [$docs['b']]])
        ->and(array_map(fn (RowResult $row): string => $row->output['verdict'], $received))->toBe(['ok-a', 'ok-b']);
});

// ── Approve: run outcome ─────────────────────────────────────────

it('collects results keyed on the staged positions', function () {
    $generator = commitCreateGenerator([['name' => 'a'], ['name' => 'b'], ['name' => 'c']], Create::records()->collectResults());

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B'], ['_index' => 2, 'name' => 'C']], 'failed' => []]);
    $run = $generator->stageInline();

    commitRowAt($run, 0)->exclude();

    $summary = $generator->commit($run);

    $stored = SolarisBatchResult::query()->with('subject')->orderBy('index')->get();
    expect($stored->pluck('index')->all())->toBe([1, 2])
        ->and($stored->pluck('key')->all())->toBe([$run->id.':1', $run->id.':2'])
        ->and($stored[0]->subject->name)->toBe('B')
        ->and($summary->results)->toHaveCount(2)
        ->and($summary->results[0]->index)->toBe(1);
});

it('runs the completion handlers, the notification and the completion message of the commit options', function () {
    config()->set('filament-solaris.batch_tracking.completion.notify', true);

    $generator = commitCreateGenerator([['name' => 'a'], ['name' => 'b']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    $run = $generator->stageInline();

    expect(RecordingHandler::$received)->toBe([]);

    $summary = $generator->commit($run, Inline::make()
        ->onCompletion([RecordingHandler::class, NotifyOnBatchCompletion::class])
        ->completionMessage(fn (BatchSummary $summary): string => $summary->succeeded.' categories written'));

    expect($summary->message)->toBe('2 categories written')
        ->and(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->runId)->toBe($run->id)
        ->and(RecordingHandler::$received[0]->status)->toBe(BatchRunStatus::Completed);

    Notification::assertNotified('2 categories written');
});

it('falls back to the completion handlers the run was staged with', function () {
    $generator = commitCreateGenerator([['name' => 'a']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline(Inline::make()->onCompletion([RecordingHandler::class]));

    $generator->commit($run);

    expect(RecordingHandler::$received)->toHaveCount(1)
        ->and(RecordingHandler::$received[0]->succeeded)->toBe(1);
});

it('runs the destination\'s afterWritten hook on commit', function () {
    $written = [];
    $generator = commitCreateGenerator([['name' => 'a']], Create::records()->afterWritten(function ($record) use (&$written): void {
        $written[] = $record->model->name;
    }));

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();

    expect($written)->toBe([]);

    $generator->commit($run);

    expect($written)->toBe(['A']);
});

// ── Review Focus 4 ───────────────────────────────────────────────

it('fails a row whose source model was deleted between staging and commit', function () {
    $a = SeedCategory::create(['name' => 'a']);
    $b = SeedCategory::create(['name' => 'b']);

    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')))
        ->resultsTo(Update::records());

    AiGenerator::fake(['records' => [['id' => $a->id, 'description' => 'about a'], ['id' => $b->id, 'description' => 'about b']], 'failed' => []]);
    $run = $generator->stageInline();

    $a->delete();

    $summary = $generator->commit($run);

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and($b->fresh()->description)->toBe('about b')
        ->and(SolarisBatchProblem::query()->sole()->reason)->toContain('no longer exists')
        ->and($run->fresh()->stagedRecords()->count())->toBe(0);
});

it('re-fetches each handler row as its own model class', function () {
    $category = SeedCategory::create(['name' => 'cat']);
    $other = CommitOtherCategory::create(['name' => 'other']);
    $received = [];

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(commitVerdictSchema())
        ->inputRows(Rows::from([$category, $other])->context(['name']))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row->source;
        }));

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok']], 'failed' => []]);
    $run = $generator->stageInline();

    $generator->commit($run);

    expect($received[0])->toBeInstanceOf(SeedCategory::class)
        ->and($received[0])->not->toBeInstanceOf(CommitOtherCategory::class)
        ->and($received[0]->getKey())->toBe($category->id)
        ->and($received[1])->toBeInstanceOf(CommitOtherCategory::class)
        ->and($received[1]->getKey())->toBe($other->id);
});

it('refuses to commit or discard another user\'s run', function (string $method) {
    signInCommitUser(1);
    $generator = commitCreateGenerator([['name' => 'a']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();

    signInCommitUser(2);

    expect(fn () => $generator->{$method}($run))
        ->toThrow(StagedRunException::class, filament_solaris_trans('review.not_owner'));

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->count())->toBe(1)
        ->and(SeedCategory::query()->count())->toBe(0);
})->with(['commit', 'discard']);

it('lets the owner commit headless through forUser()', function () {
    $owner = signInCommitUser(1);
    $generator = commitCreateGenerator([['name' => 'a']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();

    auth()->logout();

    $summary = $generator->forUser($owner)->commit($run);

    expect($summary->succeeded)->toBe(1);
});

it('refuses to commit or discard a run that is not staged', function (string $method) {
    $generator = commitCreateGenerator([['name' => 'a']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();
    $generator->commit($run);

    expect(fn () => $generator->{$method}($run))
        ->toThrow(StagedRunException::class, filament_solaris_trans('review.not_staged', ['status' => 'completed']));

    expect(SeedCategory::query()->count())->toBe(1);
})->with(['commit', 'discard']);

it('refuses to commit a run another request already took', function () {
    $generator = commitCreateGenerator([['name' => 'a']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();

    // A stale in-memory copy: the run was committed elsewhere meanwhile.
    $stale = SolarisBatchRun::query()->findOrFail($run->id);
    $generator->commit($run);

    expect(fn () => $generator->commit($stale))->toThrow(StagedRunException::class);
    expect(SeedCategory::query()->count())->toBe(1);
});

// ── Discard ──────────────────────────────────────────────────────

it('discards a staged run: nothing written, rows deleted, run finished as Discarded', function () {
    $handled = 0;
    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(commitVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(function () use (&$handled): void {
            $handled++;
        }));

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok']], 'failed' => []]);
    $run = $generator->stageInline(Inline::make()->onCompletion([RecordingHandler::class]));

    $generator->discard($run);
    $run->refresh();

    expect($run->status)->toBe(BatchRunStatus::Discarded)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->stagedRecords()->count())->toBe(0)
        ->and($handled)->toBe(0)
        ->and(RecordingHandler::$received)->toBe([]);
});

it('prunes a discarded run once it is past the window', function () {
    $generator = commitCreateGenerator([['name' => 'a']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();
    $generator->discard($run);

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])->assertSuccessful();
    expect(SolarisBatchRun::query()->whereKey($run->id)->exists())->toBeTrue();

    $this->travel(31)->days();

    $this->artisan('solaris:prune-batches', ['--days' => 30, '--force' => true])->assertSuccessful();
    expect(SolarisBatchRun::query()->whereKey($run->id)->exists())->toBeFalse();
});

it('keeps an excluded failed row out of the failures', function () {
    $generator = commitCreateGenerator([['name' => 'a'], ['name' => 'b']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => [['identifier' => '1', 'reason' => 'nope']]]);
    $run = $generator->stageInline();

    expect(commitRowAt($run, 1)->status)->toBe(StagedRecordStatus::Failed);
    commitRowAt($run, 1)->exclude();

    $summary = $generator->commit($run);

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(0)
        ->and(SolarisBatchProblem::query()->count())->toBe(0);
});

// ── Fix round 1: model identity out of row data ─────────────────

it('does not re-fetch an array row that carries _model / _key keys as a model', function () {
    $victim = SeedCategory::create(['name' => 'victim']);
    $received = [];

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(commitVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a', '_model' => SeedCategory::class, '_key' => $victim->id]]))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row->source;
        }));

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);
    $run = $generator->stageInline();

    $staged = commitRowAt($run, 0);
    expect($staged->source)->toBe(['name' => 'a'])
        ->and($staged->source_type)->toBeNull()
        ->and($staged->source_key)->toBeNull();

    $generator->commit($run);

    expect($received)->toBe([['name' => 'a']]);
});

it('updates an array row by its own primary key only, keyed on it', function () {
    $a = SeedCategory::create(['name' => 'a']);
    $other = SeedCategory::create(['name' => 'other']);

    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from([
            ['id' => $a->id, 'name' => 'a', '_model' => SeedCategory::class, '_key' => $other->id],
            ['id' => 999, 'name' => 'gone'],
        ])->onePerCall())
        ->resultsTo(Update::records());

    // Array rows update one call per row (a batched update takes models).
    AiGenerator::fakeEach([['description' => 'about a'], ['description' => 'about gone']]);
    $run = $generator->stageInline();

    $summary = $generator->commit($run);

    expect($a->fresh()->description)->toBe('about a')
        ->and($other->fresh()->description)->toBeNull()
        ->and($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and(SolarisBatchProblem::query()->sole()->identifier)->toBe('999');
});

it('fails a row whose source type is not one the run was staged with', function (string $type) {
    $category = SeedCategory::create(['name' => 'cat']);
    SeedCategory::create(['name' => 'b']);
    signInCommitUser(1);
    auth()->logout();
    $received = [];

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(commitVerdictSchema())
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id')))
        ->resultsTo(Handle::using(function (RowResult $row) use (&$received): void {
            $received[] = $row->source;
        }));

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok']], 'failed' => []]);
    $run = $generator->stageInline();

    commitRowAt($run, 0)->update(['source_type' => $type, 'source_key' => '1']);

    $summary = $generator->commit($run);

    expect($received)->toHaveCount(1)
        ->and($received[0]->name)->toBe('b')
        ->and($summary->failed)->toBe(1)
        ->and(SolarisBatchProblem::query()->sole()->reason)->toContain('source type not allowed');
})->with([
    'another model class' => [User::class],
    'an unknown morph alias' => ['nope'],
]);

it('refuses an update row whose model is not the generator\'s model class', function () {
    $a = SeedCategory::create(['name' => 'a']);
    $user = signInCommitUser(1);
    auth()->logout();

    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()))
        ->resultsTo(Update::records());

    AiGenerator::fake(['records' => [['id' => $a->id, 'description' => 'about a']], 'failed' => []]);
    $run = $generator->stageInline();

    // Even if the run's allow-list named it, Update writes only its own model class.
    $run->update(['meta' => [...$run->meta, 'staging' => [...$run->meta['staging'], 'source_types' => [SeedCategory::class, User::class]]]]);
    commitRowAt($run, 0)->update(['source_type' => User::class, 'source_key' => (string) $user->id]);

    $summary = $generator->commit($run->fresh());

    expect($summary->failed)->toBe(1)
        ->and($a->fresh()->description)->toBeNull()
        ->and(SolarisBatchProblem::query()->sole()->reason)->toContain('source type not allowed');
});

it('keeps the staged count when the commit sets total to the committed rows', function () {
    $generator = commitCreateGenerator([['name' => 'a'], ['name' => 'b'], ['name' => 'c']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B'], ['_index' => 2, 'name' => 'C']], 'failed' => []]);
    $run = $generator->stageInline();
    commitRowAt($run, 0)->exclude();

    $generator->commit($run);
    $run->refresh();

    expect($run->total)->toBe(2)
        ->and($run->meta['staged_total'])->toBe(3);
});

it('leaves the run staged when building the writer fails', function () {
    $generator = (new CommitThrowingTerminalGenerator)
        ->prompt('Name.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records());

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = $generator->stageInline();

    expect(fn () => $generator->commit($run))->toThrow(RuntimeException::class, 'misconfigured');

    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->count())->toBe(1)
        ->and(SeedCategory::query()->count())->toBe(0);
});

it('writes the rows as they are when the run is claimed, not as they were before', function () {
    $generator = (new CommitExcludeWhileClaimingGenerator)
        ->prompt('Name.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records());

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    $run = $generator->stageInline();

    $summary = $generator->commit($run);

    expect(SeedCategory::query()->pluck('name')->all())->toBe(['B'])
        ->and($summary->succeeded)->toBe(1)
        ->and($run->fresh()->total)->toBe(1);
});

class CommitOtherCategory extends SeedCategory {}

/** Excludes the first row just before the claim lands — a reviewer's edit racing the approve. */
class CommitExcludeWhileClaimingGenerator extends AiGenerator
{
    protected function claimStagedRun(SolarisBatchRun $run, array $attributes): void
    {
        $run->stagedRecords()->where('position', 0)->firstOrFail()->exclude();

        parent::claimStagedRun($run, $attributes);
    }
}

class CommitThrowingTerminalGenerator extends AiGenerator
{
    protected function buildTerminal(?SolarisBatchRun $run, bool $sanitize = true): RowTerminal
    {
        throw new RuntimeException('misconfigured');
    }
}

// ── Rejections on approve (spec 62) ──────────────────────────────

it('fails a row a model observer rejects on approve with the reason as written', function () {
    $generator = commitCreateGenerator([['name' => 'a'], ['name' => 'b']]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'Fresh'], ['_index' => 1, 'name' => 'Taken']], 'failed' => []]);
    $run = $generator->stageInline();

    SeedCategory::creating(function (SeedCategory $category): void {
        if ($category->name === 'Taken') {
            throw RowRejected::because('The category Taken already exists.');
        }
    });

    $summary = $generator->commit($run);

    $problem = SolarisBatchProblem::query()->sole();
    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['Fresh'])
        ->and($problem->reason)->toBe('The category Taken already exists.')
        ->and($problem->is_error)->toBeFalse();
});
