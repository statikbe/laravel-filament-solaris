<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;

beforeEach(function () {
    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }
});

afterEach(function () {
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function stagedRun(): SolarisBatchRun
{
    return SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Staged]);
}

function stageRow(SolarisBatchRun $run, array $attributes = []): SolarisStagedRecord
{
    return $run->stagedRecords()->create([
        'position' => 0,
        'source' => ['id' => 7, 'name' => 'old'],
        'proposed' => ['name' => 'new'],
        ...$attributes,
    ])->refresh();
}

it('mass-assigns only its own columns, not the id or timestamps', function () {
    $row = stageRow(stagedRun(), ['id' => 999, 'created_at' => '2000-01-01 00:00:00']);

    expect($row->id)->not->toBe(999)
        ->and($row->created_at->year)->not->toBe(2000)
        ->and($row->proposed)->toBe(['name' => 'new']);
});

it('relates staged rows to their run both ways', function () {
    $run = stagedRun();
    $row = stageRow($run);

    expect($run->stagedRecords()->pluck('id')->all())->toBe([$row->id])
        ->and($row->run->is($run))->toBeTrue();
});

it('casts json columns, status and defaults', function () {
    $row = stageRow(stagedRun(), ['position' => 3, 'changed_in_turn' => 2]);

    expect($row->source)->toBe(['id' => 7, 'name' => 'old'])
        ->and($row->proposed)->toBe(['name' => 'new'])
        ->and($row->status)->toBe(StagedRecordStatus::Ready)
        ->and($row->comments)->toBe([])
        ->and($row->position)->toBe(3)
        ->and($row->changed_in_turn)->toBe(2)
        ->and($row->reason)->toBeNull()
        ->and($row->draft_comment)->toBeNull();

    $row->update(['comments' => [['text' => 'shorter', 'sent_at' => '2026-12-06', 'changed' => ['name']]]]);

    expect($row->fresh()->comments)->toBe([['text' => 'shorter', 'sent_at' => '2026-12-06', 'changed' => ['name']]]);
});

it('deletes staged rows with their run', function () {
    $run = stagedRun();
    stageRow($run);
    stageRow($run, ['position' => 1]);
    $other = stageRow(stagedRun());

    $run->delete();

    expect(SolarisStagedRecord::pluck('id')->all())->toBe([$other->id]);
});

it('stores the run conversation id', function () {
    $run = stagedRun();
    $run->update(['conversation_id' => 'conv-123']);

    expect($run->fresh()->conversation_id)->toBe('conv-123');
});

it('appends draft comments on a new line and clears them', function () {
    $row = stageRow(stagedRun());

    $row->addDraftComment('make it shorter');
    expect($row->fresh()->draft_comment)->toBe('make it shorter')
        ->and($row->hasDraftComment())->toBeTrue();

    $row->addDraftComment('  and friendlier  ');
    $row->addDraftComment('   ');
    expect($row->fresh()->draft_comment)->toBe("make it shorter\nand friendlier");

    $row->clearDraftComment();
    expect($row->fresh()->draft_comment)->toBeNull()
        ->and($row->hasDraftComment())->toBeFalse();
});

it('excludes and includes a ready row', function () {
    $row = stageRow(stagedRun());

    $row->exclude();
    expect($row->fresh()->status)->toBe(StagedRecordStatus::Excluded)
        ->and($row->isExcluded())->toBeTrue();

    $row->include();
    expect($row->fresh()->status)->toBe(StagedRecordStatus::Ready);
});

it('restores a failed row to failed on include', function () {
    $row = stageRow(stagedRun(), ['status' => StagedRecordStatus::Failed, 'reason' => 'no category matched']);

    $row->exclude();
    expect($row->fresh()->status)->toBe(StagedRecordStatus::Excluded)
        ->and($row->fresh()->reason)->toBe('no category matched');

    $row->include();
    expect($row->fresh()->status)->toBe(StagedRecordStatus::Failed);
});

it('leaves a non-excluded row alone on include', function () {
    $row = stageRow(stagedRun(), ['status' => StagedRecordStatus::Failed, 'reason' => 'x']);

    $row->include();

    expect($row->fresh()->status)->toBe(StagedRecordStatus::Failed);
});

it('bumps the run updated_at on every row edit', function (string $edit) {
    $this->travelTo(now()->subDays(10));
    $run = stagedRun();
    $row = stageRow($run, ['status' => StagedRecordStatus::Excluded, 'draft_comment' => 'x']);
    $this->travelBack();

    expect($run->fresh()->updated_at->lt(now()->subDays(9)))->toBeTrue();

    match ($edit) {
        'addDraftComment' => $row->addDraftComment('more'),
        'clearDraftComment' => $row->clearDraftComment(),
        'include' => $row->include(),
        'update' => $row->update(['proposed' => ['name' => 'refined']]),
    };

    expect($run->fresh()->updated_at->gt(now()->subMinute()))->toBeTrue();
})->with(['addDraftComment', 'clearDraftComment', 'include', 'update']);

it('bumps the run without loading it, so an app that forbids lazy loading can save rows', function () {
    $this->travelTo(now()->subDays(10));
    $run = stagedRun();
    stageRow($run);
    stageRow($run);
    $this->travelBack();

    Model::preventLazyLoading();

    try {
        // Rows loaded together, as refine loads them: Laravel forbids lazy loading on those.
        $fresh = SolarisStagedRecord::query()->where('batch_run_id', $run->id)->get()->first();
        $fresh->addDraftComment('more');
        $fresh->update(['proposed' => ['name' => 'refined']]);
    } finally {
        Model::preventLazyLoading(false);
    }

    expect($fresh->relationLoaded('run'))->toBeFalse()
        ->and($run->fresh()->updated_at->gt(now()->subMinute()))->toBeTrue();
});

it('does not bump the run inside withoutTouchingOn', function () {
    $this->travelTo(now()->subDays(10));
    $run = stagedRun();
    $row = stageRow($run);
    $this->travelBack();

    Model::withoutTouchingOn([SolarisBatchRun::class], fn () => $row->update(['proposed' => ['name' => 'quiet']]));

    expect($run->fresh()->updated_at->lt(now()->subDays(9)))->toBeTrue();
});

it('bumps the run updated_at on exclude', function () {
    $this->travelTo(now()->subDays(10));
    $run = stagedRun();
    $row = stageRow($run);
    $this->travelBack();

    $row->exclude();

    expect($run->fresh()->updated_at->gt(now()->subMinute()))->toBeTrue();
});

it('resolves the staged records table from config', function () {
    expect(FilamentSolaris::config()->getBatchStagedRecordsTable())->toBe('solaris_staged_records')
        ->and(Schema::hasTable('solaris_staged_records'))->toBeTrue()
        ->and(Schema::hasColumn(FilamentSolaris::config()->getBatchRunsTable(), 'conversation_id'))->toBeTrue();

    config()->set('filament-solaris.batch_tracking.database.tables.staged_records', 'custom_staged');

    expect((new SolarisStagedRecord)->getTable())->toBe('custom_staged');
});

it('ends with one conversation_id column whatever order the runs migrations run in', function (array $order) {
    $dir = dirname(__DIR__, 3).'/database/migrations/';
    $runs = FilamentSolaris::config()->getBatchRunsTable();
    Schema::dropIfExists(FilamentSolaris::config()->getBatchStagedRecordsTable());
    Schema::dropIfExists($runs);

    foreach ($order as $name) {
        (include $dir.$name.'.php')->up();
    }

    $columns = array_filter(Schema::getColumnListing($runs), fn (string $column) => $column === 'conversation_id');

    expect($columns)->toHaveCount(1);
})->with([
    'create then add' => [['create_solaris_batch_runs_table', 'add_conversation_id_to_solaris_batch_runs_table']],
    'add then create' => [['add_conversation_id_to_solaris_batch_runs_table', 'create_solaris_batch_runs_table']],
]);

it('adds is_error to a problems table created without it, idempotently, and leaves a fresh one as is', function () {
    $problems = FilamentSolaris::config()->getBatchProblemsTable();
    $migration = dirname(__DIR__, 3).'/database/migrations/add_is_error_to_solaris_batch_problems_table.php';

    // A fresh install: the create stub has it; the add migration is a no-op.
    expect(Schema::hasColumn($problems, 'is_error'))->toBeTrue();
    (include $migration)->up();
    expect(array_filter(Schema::getColumnListing($problems), fn (string $c) => $c === 'is_error'))->toHaveCount(1);

    // An upgrade from a release without it: added once, defaulting to false.
    Schema::table($problems, fn ($table) => $table->dropColumn('is_error'));
    expect(Schema::hasColumn($problems, 'is_error'))->toBeFalse();

    (include $migration)->up();
    (include $migration)->up();

    expect(array_filter(Schema::getColumnListing($problems), fn (string $c) => $c === 'is_error'))->toHaveCount(1);

    $run = SolarisBatchRun::start('x', null, null, 1, [], [], false, false, null);
    DB::table($problems)->insert(['batch_run_id' => $run->id, 'type' => 'failure', 'reason' => 'old', 'created_at' => now(), 'updated_at' => now()]);

    expect(SolarisBatchProblem::query()->sole()->is_error)->toBeFalse();
});

it('backfills is_error for problems recorded before the flag, by their exception prefixes', function () {
    $problems = FilamentSolaris::config()->getBatchProblemsTable();
    Schema::table($problems, fn ($table) => $table->dropColumn('is_error'));

    $run = SolarisBatchRun::start('x', null, null, 1, [], [], false, false, null);
    $reasons = [
        'job failed: boom',
        'AI call error: provider at 10.0.0.7',
        'AI response error: bad json',
        'attachments error: /var/files/x.pdf',
        'write error: SQLSTATE[23000]',
        'staging error: x',
        'handler error: x',
        'chunk hook error: x',
        'not a category',
        'source record no longer exists: x 1',
    ];
    foreach ($reasons as $reason) {
        DB::table($problems)->insert(['batch_run_id' => $run->id, 'type' => 'failure', 'reason' => $reason, 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table($problems)->insert(['batch_run_id' => $run->id, 'type' => 'hook_error', 'reason' => 'row hook error: x', 'created_at' => now(), 'updated_at' => now()]);

    (include dirname(__DIR__, 3).'/database/migrations/add_is_error_to_solaris_batch_problems_table.php')->up();

    expect(SolarisBatchProblem::query()->orderBy('id')->get()->mapWithKeys(fn ($p): array => [$p->reason => $p->is_error])->all())->toBe([
        'job failed: boom' => true,
        'AI call error: provider at 10.0.0.7' => true,
        'AI response error: bad json' => true,
        'attachments error: /var/files/x.pdf' => true,
        'write error: SQLSTATE[23000]' => true,
        'staging error: x' => true,
        'handler error: x' => true,
        'chunk hook error: x' => true,
        'not a category' => false,
        'source record no longer exists: x 1' => false,
        'row hook error: x' => true,
    ]);
});

it('adds conversation_id when upgrading a runs table created without it', function () {
    $runs = FilamentSolaris::config()->getBatchRunsTable();
    Schema::dropIfExists(FilamentSolaris::config()->getBatchStagedRecordsTable());
    Schema::table($runs, function ($table) {
        $table->dropIndex(['conversation_id']);
        $table->dropColumn('conversation_id');
    });
    expect(Schema::hasColumn($runs, 'conversation_id'))->toBeFalse();

    (include dirname(__DIR__, 3).'/database/migrations/add_conversation_id_to_solaris_batch_runs_table.php')->up();

    expect(Schema::hasColumn($runs, 'conversation_id'))->toBeTrue();
});

it('adds edited_fields and edits to a staged records table created without them, idempotently, and casts them (spec 63)', function () {
    $staged = FilamentSolaris::config()->getBatchStagedRecordsTable();
    $migration = dirname(__DIR__, 3).'/database/migrations/add_edited_fields_to_solaris_staged_records_table.php';

    // A fresh install: the create stub has it; the add migration is a no-op.
    expect(Schema::hasColumn($staged, 'edited_fields'))->toBeTrue();
    (include $migration)->up();
    expect(array_filter(Schema::getColumnListing($staged), fn (string $c) => $c === 'edited_fields'))->toHaveCount(1);

    // An upgrade from a release without them: added once.
    Schema::table($staged, fn ($table) => $table->dropColumn(['edited_fields', 'edits']));
    (include $migration)->up();
    (include $migration)->up();

    expect(array_filter(Schema::getColumnListing($staged), fn (string $c) => in_array($c, ['edited_fields', 'edits'], true)))->toHaveCount(2);

    // An install that already ran the first version of this migration (edited_fields only): edits is added.
    Schema::table($staged, fn ($table) => $table->dropColumn('edits'));
    (include $migration)->up();

    expect(Schema::hasColumn($staged, 'edits'))->toBeTrue();

    $row = stageRow(stagedRun(), ['edited_fields' => ['name'], 'edits' => [['user_id' => 1, 'changes' => ['name' => ['a', 'b']]]]]);

    expect($row->edited_fields)->toBe(['name'])
        ->and($row->edits)->toBe([['user_id' => 1, 'changes' => ['name' => ['a', 'b']]]])
        ->and(stageRow(stagedRun())->edited_fields)->toBeNull()
        ->and(stageRow(stagedRun())->edits)->toBe([]);
});
