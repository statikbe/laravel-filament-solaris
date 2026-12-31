<?php

use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchRunConfig;
use Statikbe\FilamentSolaris\Support\Batch\RecordWriter;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\OtherConnectionTask;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategoryStatus;

/*
 * Spec 70: fixed attributes are the app's own values on every created record. The
 * AI is not asked for them, they win, and they are saved when not fillable.
 */

/** `project_id` and `secret` are not fillable; guarded is Laravel's default, everything. */
class FixedAttributesTask extends Model
{
    protected $table = 'fixed_attributes_tasks';

    protected $fillable = ['title', 'status'];

    protected $casts = [
        'project_id' => 'integer',
        'status' => SeedCategoryStatus::class,
        'due_on' => 'immutable_date',
        'options' => 'array',
    ];

    public function setCodeAttribute(string $value): void
    {
        $this->attributes['code'] = strtoupper($value);
    }
}

class FixedAttributesUnguardedTask extends FixedAttributesTask
{
    protected $fillable = [];

    protected $guarded = [];
}

/** Overrides the writer with its 0.6 signature, as an app may. */
class FixedAttributesOwnWriterGenerator extends AiGenerator
{
    protected function buildRecordWriter(string $resultKeyPrefix = '', ?SanitizerExecutor $sanitizers = null): RecordWriter
    {
        return parent::buildRecordWriter($resultKeyPrefix, $sanitizers);
    }
}

beforeEach(function () {
    Sleep::fake();
    RecordingStagedRunConfigurator::reset();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('fixed_attributes_tasks');
    Schema::create('fixed_attributes_tasks', function ($table) {
        $table->id();
        $table->string('title');
        $table->integer('project_id')->nullable();
        $table->string('status')->nullable();
        $table->date('due_on')->nullable();
        $table->text('options')->nullable();
        $table->string('code')->nullable()->unique();
        $table->string('secret')->nullable();
        $table->timestamps();
    });

    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }

    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', config('database.default'));
    config()->set('filament-solaris.batch_tracking.completion.notify', false);
});

afterEach(function () {
    AiGeneratorFake::reset();
    FixedAttributesTask::flushEventListeners();
    FixedAttributesUnguardedTask::flushEventListeners();
    Schema::dropIfExists('fixed_attributes_tasks');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** @param  array<string, mixed>  $fixed */
function fixedAttributesGenerator(array $fixed = [], ?Rows $rows = null, string $model = FixedAttributesTask::class): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Plan it.')
        ->forModel($model)
        ->inputRows($rows ?? Rows::from([['text' => 'x']]))
        ->resultsTo(Create::records()->fixedAttributes($fixed));
}

/**
 * Run on one of the four paths; a staged run is approved by a generator without
 * fixed attributes, as the action's overlay does.
 *
 * @param  Closure(array<string, mixed>): AiGenerator  $generator
 * @param  array<string, mixed>  $fixed
 */
function runWithFixedAttributes(Closure $generator, array $fixed, string $method): void
{
    $result = $generator($fixed)->{$method}();

    if (str_starts_with($method, 'stage')) {
        $generator([])->commit($result->refresh());
    }
}

/** @param  array<string, mixed>  ...$records */
function fakeFixedAttributesAnswer(array ...$records): void
{
    AiGenerator::fake([
        'records' => array_map(fn (array $record, int $index): array => ['_index' => $index, ...$record], $records, array_keys($records)),
        'failed' => [],
    ]);
}

/** @return array<int, array<int, string>> the record fields asked for, per AI call */
function fixedAttributesSchemas(bool $perRow = false, int $calls = 1): array
{
    $schemas = [];

    AiGenerator::assertPrompted(function (AgentPrompt $prompt) use (&$schemas, $perRow, $calls): bool {
        $schema = new JsonSchemaTypeFactory;
        $properties = $schema->object($prompt->agent->schema($schema))->toArray()['properties'];
        $schemas[] = array_keys($perRow ? $properties : $properties['records']['items']['properties']);

        // The assertion stops at the first match.
        return count($schemas) === $calls;
    });

    return $schemas;
}

/** Make the stored config of a staged run unreadable, as a rotated app key does. */
function breakFixedAttributesConfig(SolarisBatchRun $run): SolarisBatchRun
{
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'config' => 'unreadable']]]);

    return $run->fresh();
}

dataset('fixed attribute paths', ['runInline', 'runQueued', 'stageInline', 'stageQueued']);

// ── Writing ──────────────────────────────────────────────────────

it('writes them on every created record, over the value of the AI', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a', 'project_id' => 99], ['title' => 'b']);

    runWithFixedAttributes(
        fn (array $fixed): AiGenerator => fixedAttributesGenerator($fixed, Rows::from([['text' => 'x'], ['text' => 'y']]))
            ->sanitizeField('project_id', new StripTagsSanitizer),
        ['project_id' => 5],
        $method,
    );

    expect(FixedAttributesTask::pluck('project_id', 'title')->all())->toBe(['a' => 5, 'b' => 5]);
})->with('fixed attribute paths');

it('writes them with one call per row', function (string $method) {
    AiGenerator::fake(['title' => 'a', 'project_id' => 99]);

    runWithFixedAttributes(
        fn (array $fixed): AiGenerator => fixedAttributesGenerator($fixed, Rows::from([['text' => 'x']])->onePerCall()),
        ['project_id' => 5],
        $method,
    );

    expect(FixedAttributesTask::sole()->project_id)->toBe(5)
        ->and(fixedAttributesSchemas(perRow: true)[0])->toBe(['title', 'status']);
})->with('fixed attribute paths');

it('does not sanitize them', function (string $method) {
    fakeFixedAttributesAnswer(['title' => '<b>a</b>', 'code' => '<i>ai</i>']);

    runWithFixedAttributes(
        fn (array $fixed): AiGenerator => fixedAttributesGenerator($fixed)->sanitize(new StripTagsSanitizer),
        ['secret' => '<b>kept</b>'],
        $method,
    );

    expect(FixedAttributesTask::sole())->title->toBe('a')->secret->toBe('<b>kept</b>');
})->with('fixed attribute paths');

it('keeps mass assignment protection for the values of the AI', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a', 'secret' => 'from the AI']);

    runWithFixedAttributes(fixedAttributesGenerator(...), ['project_id' => 5], $method);

    expect(FixedAttributesTask::sole())->project_id->toBe(5)->secret->toBeNull();
})->with('fixed attribute paths');

it('writes them on a model that guards nothing', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a', 'project_id' => 99]);

    runWithFixedAttributes(
        fn (array $fixed): AiGenerator => fixedAttributesGenerator($fixed, model: FixedAttributesUnguardedTask::class),
        ['project_id' => 5],
        $method,
    );

    expect(FixedAttributesTask::sole()->project_id)->toBe(5)
        ->and(fixedAttributesSchemas()[0])->toContain('title', 'secret')->not->toContain('project_id');
})->with('fixed attribute paths');

it('goes through casts and mutators', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a', 'status' => 'not a status']);

    runWithFixedAttributes(fixedAttributesGenerator(...), [
        'status' => SeedCategoryStatus::Draft,
        'due_on' => CarbonImmutable::parse('2027-03-01'),
        'options' => ['a' => [1, null]],
        'code' => 'abc',
    ], $method);

    $task = FixedAttributesTask::sole();
    expect($task)->status->toBe(SeedCategoryStatus::Draft)->options->toBe(['a' => [1, null]])->code->toBe('ABC')
        ->and($task->due_on->toDateString())->toBe('2027-03-01');
})->with('fixed attribute paths');

it('carries them in a serialized job', function () {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $config = new BatchRunConfig(...[
        ...get_object_vars(makeRunConfig(SolarisBatchRun::create(['action_name' => 'import', 'status' => BatchRunStatus::Processing, 'total' => 1, 'meta' => runMeta()])->id)),
        'modelClass' => FixedAttributesTask::class,
        'fixedAttributes' => ['due_on' => CarbonImmutable::parse('2027-03-01'), 'status' => SeedCategoryStatus::Draft],
    ]);

    unserialize(serialize(new ProcessChunkJob($config, 'Plan it.', [['text' => 'x']])))->handle();

    expect(FixedAttributesTask::sole())->status->toBe(SeedCategoryStatus::Draft)
        ->and(FixedAttributesTask::sole()->due_on->toDateString())->toBe('2027-03-01');
});

it('fires the model events once, with the fixed value', function () {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $events = [];
    foreach (['creating', 'created', 'updating', 'saving', 'saved'] as $event) {
        FixedAttributesTask::{$event}(function (FixedAttributesTask $task) use (&$events, $event): void {
            $events[] = [$event, $task->project_id];
        });
    }

    fixedAttributesGenerator(['project_id' => 5])->runInline();

    expect($events)->toBe([['saving', 5], ['creating', 5], ['created', 5], ['saved', 5]]);
});

it('creates the model as a run without them does', function (array $fixed) {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $connections = [];
    FixedAttributesTask::creating(function (FixedAttributesTask $task) use (&$connections): void {
        $connections[] = $task->getConnectionName();
    });

    fixedAttributesGenerator($fixed)->runInline();

    expect($connections)->toBe([config('database.default')]);
})->with(['without' => [[]], 'with' => [['project_id' => 5]]]);

it('drops the value of the AI in any case', function () {
    fakeFixedAttributesAnswer(['title' => 'a', 'PROJECT_ID' => 99]);

    $attributes = [];
    FixedAttributesUnguardedTask::creating(function (Model $task) use (&$attributes): void {
        $attributes = array_keys($task->getAttributes());
    });

    fixedAttributesGenerator(['project_id' => 5], model: FixedAttributesUnguardedTask::class)->runInline();

    expect(FixedAttributesTask::sole()->project_id)->toBe(5)
        ->and($attributes)->not->toContain('PROJECT_ID');
});

it('fails only the row the database refuses', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a'], ['title' => 'b']);

    // Unique: the first record takes the code, the second is refused.
    runWithFixedAttributes(
        fn (array $fixed): AiGenerator => fixedAttributesGenerator($fixed, Rows::from([['text' => 'x'], ['text' => 'y']])),
        ['code' => 'one'],
        $method,
    );

    $problems = SolarisBatchRun::sole()->problems;
    expect(FixedAttributesTask::pluck('title')->all())->toBe(['a'])
        ->and(json_encode($problems))->toContain('write error: ');
})->with(['stageInline', 'runQueued', 'stageQueued']);

it('writes them with a record writer of an app', function () {
    fakeFixedAttributesAnswer(['title' => 'a']);

    FixedAttributesOwnWriterGenerator::make()
        ->prompt('Plan it.')->forModel(FixedAttributesTask::class)
        ->inputRows(Rows::from([['text' => 'x']]))
        ->resultsTo(Create::records()->fixedAttributes(['project_id' => 5]))
        ->runInline();

    expect(FixedAttributesTask::sole()->project_id)->toBe(5);
});

// ── The schema ───────────────────────────────────────────────────

it('does not ask the AI for them', function (string $method, array $only, array $expected) {
    fakeFixedAttributesAnswer(['title' => 'a']);

    $run = fixedAttributesGenerator(['status' => SeedCategoryStatus::Draft])->only($only)->{$method}();

    expect(fixedAttributesSchemas())->toBe([[...$expected, '_index']]);

    if (str_starts_with($method, 'stage')) {
        expect($run->refresh()->meta['staging']['columns'])->toBe($expected)
            ->and(AiGenerator::stagedRowEditor($run)->fields())->toBe($expected);
    }
})->with('fixed attribute paths')->with([
    'every column' => [[], ['title']],
    'only others' => [['title'], ['title']],
    'only names it' => [['title', 'status'], ['title']],
]);

it('does not ask for them on a refine, whatever the generator has', function (array $own, bool $rebuilt) {
    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'title' => 'a']], 'failed' => []],
        ['records' => [['_row' => 1, 'title' => 'A', 'status' => 'x']], 'failed' => []],
    ]);
    $run = fixedAttributesGenerator(['status' => SeedCategoryStatus::Draft])->stageInline();
    $run->stagedRecords()->sole()->update(['draft_comment' => 'Capitals, please.']);

    ($rebuilt ? AiGenerator::fromStagedRun($run) : fixedAttributesGenerator($own))->refine($run);

    expect(fixedAttributesSchemas(calls: 2)[1])->toBe(['title', '_row'])
        ->and($run->stagedRecords()->sole()->proposed)->toBe(['title' => 'A']);
})->with([
    'none of its own' => [[], false],
    'another of its own' => [['title' => 'own'], false],
    'rebuilt from the run' => [[], true],
]);

it('uses its own again after a refine', function () {
    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'title' => 'a']], 'failed' => []],
        ['records' => [['_row' => 1, 'title' => 'A']], 'failed' => []],
        ['records' => [['_index' => 0, 'title' => 'b']], 'failed' => []],
    ]);
    $run = fixedAttributesGenerator(['project_id' => 1])->stageInline();
    $run->stagedRecords()->sole()->update(['draft_comment' => 'Capitals, please.']);

    $generator = fixedAttributesGenerator(['project_id' => 2]);
    $generator->refine($run);
    $generator->runInline();

    expect(FixedAttributesTask::sole()->project_id)->toBe(2);
});

// ── Checks before the run ────────────────────────────────────────

it('refuses an unknown column before the AI call', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a']);

    expect(fn () => fixedAttributesGenerator(['project' => 5])->{$method}())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->fixedAttributes(): FixedAttributesTask has no column project.')
        ->and(SolarisBatchRun::count())->toBe(0);
    AiGenerator::assertNotCalled();
})->with('fixed attribute paths');

it('checks and writes on the connection of the model', function () {
    fakeFixedAttributesAnswer(['title' => 'a']);
    OtherConnectionTask::createTable();

    fixedAttributesGenerator(['project_id' => 5], model: OtherConnectionTask::class)->runInline();

    expect(OtherConnectionTask::sole())->title->toBe('a')->project_id->toBe(5);
});

it('refuses a closure or a model', function (Closure $value, string $message) {
    expect(fn () => Create::records()->fixedAttributes(['project_id' => $value()]))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'closure' => [fn (): Closure => fn () => 1, 'AiGenerator: ->fixedAttributes() takes plain values, enums and dates only; project_id is a Closure.'],
    'model' => [fn (): Model => new FixedAttributesTask, 'project_id is a FixedAttributesTask. Pass its key.'],
]);

it('refuses to stage when they cannot be stored with the run', function () {
    fakeFixedAttributesAnswer(['title' => 'a']);
    config()->set('app.key', null);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstances();

    expect(fn () => fixedAttributesGenerator(['project_id' => 5])->stageInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->fixedAttributes() are stored with a run under review, but this run has a config that cannot be stored (')
        ->and(SolarisBatchRun::count())->toBe(0);
    AiGenerator::assertNotCalled();
});

// ── Refine and approve ───────────────────────────────────────────

it('approves with the values of the start', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a']);

    $run = fixedAttributesGenerator(['project_id' => 1])->{$method}()->refresh();
    fixedAttributesGenerator(['project_id' => 2, 'secret' => 'later'])->commit($run);

    expect($run->meta['staging']['fixed_attributes'])->toBeTrue()
        ->and(FixedAttributesTask::sole())->project_id->toBe(1)->secret->toBeNull();
})->with(['stageInline', 'stageQueued']);

it('stops an approve when a stored column is gone', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $run = fixedAttributesGenerator(['secret' => 'x'])->{$method}()->refresh();
    Schema::table('fixed_attributes_tasks', fn ($table) => $table->dropColumn('secret'));

    expect(fn () => fixedAttributesGenerator()->commit($run))
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->fixedAttributes(): FixedAttributesTask has no column secret.')
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->count())->toBe(1)
        ->and(FixedAttributesTask::count())->toBe(0);
})->with(['stageInline', 'stageQueued']);

it('ignores an unknown column on the approving generator', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $run = fixedAttributesGenerator(['project_id' => 1])->{$method}()->refresh();

    fixedAttributesGenerator(['project' => 2])->commit($run);

    expect(FixedAttributesTask::sole()->project_id)->toBe(1);
})->with(['stageInline', 'stageQueued']);

it('keeps the stored values when a configurator restores the destination', function (string $method) {
    fakeFixedAttributesAnswer(['title' => 'a', 'status' => 'not a status']);
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator
        ->resultsTo(Create::records()->afterWritten(fn () => null)->fixedAttributes(['project_id' => 2]));
    RecordingStagedRunConfigurator::$canReviewUsing = fn (): bool => true;

    $run = AiGenerator::make()->prompt('Plan it.')->forModel(FixedAttributesTask::class)
        ->inputRows(Rows::from([['text' => 'x']]))
        ->resultsTo(Create::records()->afterWritten(fn () => null)->fixedAttributes(['project_id' => 1, 'status' => SeedCategoryStatus::Draft]))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->{$method}();

    if ($method === 'stageQueued') {
        AiGenerator::fromStagedRun($run->refresh())->commit($run);
    }

    expect(FixedAttributesTask::sole())->project_id->toBe(1)->status->toBe(SeedCategoryStatus::Draft);
})->with(['runQueued', 'stageQueued']);

it('refuses a refine or approve when the stored values cannot be read', function (string $method, string $step) {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $run = breakFixedAttributesConfig(fixedAttributesGenerator(['project_id' => 1])->{$method}());
    $run->stagedRecords()->sole()->update(['draft_comment' => 'Capitals, please.']);

    expect(fn () => fixedAttributesGenerator(['project_id' => 2])->{$step}($run))->toThrow(
        StagedRunException::class,
        'The settings of this review can no longer be read. Discard it and start again.',
    )
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged)
        ->and($run->stagedRecords()->count())->toBe(1)
        ->and(FixedAttributesTask::count())->toBe(0);
    AiGenerator::assertCalledTimes(1);

    fixedAttributesGenerator()->discard($run);
    expect($run->fresh()->status)->toBe(BatchRunStatus::Discarded);
})->with(['stageInline', 'stageQueued'])->with(['refine', 'commit']);

it('tells the reviewer to discard when the stored values cannot be read', function () {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $this->actingAs($user = (new User)->forceFill(['id' => 7]));
    $run = breakFixedAttributesConfig(fixedAttributesGenerator(['project_id' => 1])->forUser($user)->stageInline());

    expect(ReviewOperation::Commit->handle($run->id, fn (): AiGenerator => fixedAttributesGenerator()))->toBeFalse();
    Notification::assertNotified('The settings of this review can no longer be read. Discard it and start again.');
});

it('never takes those of the approving generator for a run without them', function (bool $readable) {
    fakeFixedAttributesAnswer(['title' => 'a']);
    $run = fixedAttributesGenerator()->stageInline();

    fixedAttributesGenerator(['project_id' => 2])->commit($readable ? $run : breakFixedAttributesConfig($run), Inline::make());

    expect(FixedAttributesTask::sole()->project_id)->toBeNull();
})->with(['readable config' => true, 'unreadable config' => false]);

// ── Without them ─────────────────────────────────────────────────

it('changes nothing for a run without them', function () {
    fakeFixedAttributesAnswer(['title' => 'a']);

    $run = fixedAttributesGenerator()->except(['status'])->stageInline();
    $config = Crypt::decrypt($run->meta['review']['config'])->run;

    expect(fixedAttributesSchemas())->toBe([['title', '_index']])
        ->and(array_keys($run->meta['staging']))->toBe(['columns', 'source_types', 'identified_by'])
        ->and($config->exceptColumns)->toBe(['status'])
        ->and($config->fixedAttributes)->toBe([]);
});

it('reads a config and a job stored without them', function () {
    $config = makeRunConfig('run-1');
    $properties = get_object_vars($config);
    unset($properties['fixedAttributes'], $properties['runData']);
    $old = 'O:'.strlen(BatchRunConfig::class).':"'.BatchRunConfig::class.'"'.substr(serialize($properties), 1);
    $job = str_replace(serialize($config), $old, serialize(new ProcessChunkJob($config, 'Plan it.', [])));

    expect($job)->not->toContain('fixedAttributes')
        ->and(unserialize($old)->fixedAttributes)->toBe([])
        ->and(unserialize($job)->config->fixedAttributes)->toBe([]);
});
