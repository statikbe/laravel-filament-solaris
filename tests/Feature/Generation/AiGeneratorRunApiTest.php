<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Sanitizers\TrimSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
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
        $table->text('description')->nullable();
        $table->integer('weight')->default(0);
        $table->boolean('is_active')->default(true);
        $table->string('status')->default('draft');
        $table->integer('priority')->default(1);
        $table->timestamps();
    });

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

/**
 * @param  array<int, array<string, mixed>>  $records
 */
function runApiResponse(array $records): Closure
{
    return fn (array $batch): BatchResponse => BatchResponse::fromArray(['records' => $records, 'failed' => []]);
}

// ── Restated batch scenarios (AiGeneratorBatchTest) ──────────────────

it('runs a headless records-loop and creates records, returning a BatchSummary', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Create::records())
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']]))
        ->runInline();

    expect($summary)->toBeInstanceOf(BatchSummary::class)
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(0)
        ->and(SeedCategory::query()->pluck('name')->all())->toEqualCanonicalizing(['A', 'B']);
});

it('sanitizes generated values before writing records (records loop)', function () {
    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'x']]))
        ->resultsTo(Create::records())
        ->sanitize(new StripTagsSanitizer)
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'Clean <script>bad</script>']]))
        ->runInline();

    expect(SeedCategory::query()->value('name'))->toBe('Clean bad');
});

it('applies a per-field sanitizer, default elsewhere', function () {
    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'x']]))
        ->resultsTo(Create::records())
        ->sanitize(new StripTagsSanitizer)
        ->sanitizeField('slug', new TrimSanitizer)
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => '<b>N</b>', 'slug' => '  <b>keep</b> ']]))
        ->runInline();

    $row = SeedCategory::query()->first();
    expect($row->name)->toBe('N')
        ->and($row->slug)->toBe('<b>keep</b>');
});

it('sanitizes from-scratch generated values', function () {
    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(1))
        ->resultsTo(Create::records())
        ->prompt('seed')
        ->sanitize(new StripTagsSanitizer)
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'Seed <i>x</i>']]))
        ->runInline();

    expect(SeedCategory::query()->value('name'))->toBe('Seed x');
});

it('seeds records from scratch with Rows::generate()', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->prompt('Generate categories')
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']]))
        ->runInline();

    expect($summary)->toBeInstanceOf(BatchSummary::class)
        ->and($summary->succeeded)->toBe(2)
        ->and($summary->failed)->toBe(0)
        ->and(SeedCategory::query()->pluck('name')->all())->toEqualCanonicalizing(['A', 'B']);
});

it('captures write failures from scratch as summary failures', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(2))
        ->resultsTo(Create::records())
        ->prompt('Generate categories')
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => null]]))
        ->runInline();

    expect($summary->succeeded)->toBe(1)
        ->and($summary->failed)->toBe(1);
});

it('updates source models on a headless update records-loop', function () {
    $one = SeedCategory::create(['name' => 'old-1']);
    $two = SeedCategory::create(['name' => 'old-2']);

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::all()))
        ->resultsTo(Update::records())
        ->responseGenerator(runApiResponse([
            ['id' => $one->id, 'name' => 'new-1'],
            ['id' => $two->id, 'name' => 'new-2'],
        ]))
        ->runInline();

    expect($one->fresh()->name)->toBe('new-1')
        ->and($two->fresh()->name)->toBe('new-2');
});

it('persists a tracked run and exposes its id on the summary', function () {
    $summary = AiGenerator::make()
        ->eventSource('headless-demo')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'A']]))
        ->runInline(Inline::make()->track());

    expect($summary->runId)->not->toBeNull();

    $run = SolarisBatchRun::find($summary->runId);
    expect($run)->not->toBeNull()
        ->and($run->action_name)->toBe('headless-demo')
        ->and($run->status)->toBe(BatchRunStatus::Completed);
});

// ── Restated queued scenarios (AiGeneratorQueuedTest) ────────────────

it('returns the run handle and dispatches one ProcessChunkJob per chunk', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->eventSource('headless-queued')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->runQueued();

    expect($run)->toBeInstanceOf(SolarisBatchRun::class)
        ->and($run->action_name)->toBe('headless-queued')
        ->and($run->status)->toBe(BatchRunStatus::Processing)
        ->and($run->total)->toBe(3);

    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 2
        && $batch->jobs->every(fn ($job) => $job instanceof ProcessChunkJob));
});

it('end-to-end: runQueued() processes the batch and completes the run (sync queue)', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A', 'slug' => 'a'], ['_index' => 1, 'name' => 'B', 'slug' => 'b']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C', 'slug' => 'c']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->eventSource('headless-queued')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2))
        ->resultsTo(Create::records())
        ->runQueued();

    expect(SeedCategory::count())->toBe(3)
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed)
        ->and($run->succeeded)->toBe(3);
});

it('sanitizes records on the queued worker (class sanitizer travels in the config)', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'Hi <script>x</script>', 'slug' => 'a']], 'failed' => []],
    ]);

    AiGenerator::make()
        ->eventSource('q-sanitize')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->sanitize(new StripTagsSanitizer)
        ->runQueued();

    expect(SeedCategory::query()->value('name'))->toBe('Hi x');
});

it('rejects a closure sanitizer on runQueued() — it cannot serialise to the worker', function () {
    expect(fn () => AiGenerator::make()
        ->eventSource('q-bad')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->sanitize(fn (string $v): string => $v)
        ->runQueued())
        ->toThrow(RuntimeException::class, 'serialis');
});

it('dispatches a from-scratch queued single call (no source)', function () {
    config()->set('queue.default', 'sync');

    AiGenerateActionFake::activate([
        'records' => [['_index' => 0, 'name' => 'Seeded', 'slug' => 'seeded']],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->eventSource('headless-seed')
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::generate(1))
        ->prompt('Generate a category')
        ->resultsTo(Create::records())
        ->runQueued();

    expect(SeedCategory::where('name', 'Seeded')->exists())->toBeTrue()
        ->and($run->refresh()->status)->toBe(BatchRunStatus::Completed);
});

// ── Each object's setters reach the run ──────────────────────────────

it('chunks source rows by perCall()', function () {
    $sizes = [];

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd'], ['name' => 'e']])->perCall(2))
        ->resultsTo(Create::records())
        ->responseGenerator(function (array $batch) use (&$sizes): BatchResponse {
            $sizes[] = count($batch);

            return BatchResponse::fromArray(['records' => [], 'failed' => []]);
        })
        ->runInline();

    expect($sizes)->toBe([2, 2, 1]);
});

it('passes context() columns and userInput() to the batch prompt', function () {
    SolarisAgent::fake([['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]]);

    $seen = null;

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->prompt(function (array $rows, array $userInput) use (&$seen): string {
            $seen = [$rows, $userInput];

            return 'Enrich.';
        })
        ->inputRows(Rows::from([['name' => 'a', 'slug' => 'secret']])->context(['name'])->userInput(['tone' => 'warm']))
        ->resultsTo(Create::records())
        ->runInline();

    expect($seen[0])->toBe([['name' => 'a']])
        ->and($seen[1])->toBe(['tone' => 'warm']);
});

it('passes generated-row count and userInput() to the from-scratch prompt', function () {
    SolarisAgent::fake([['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]]);

    $seenInput = null;

    AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->prompt(function (array $userInput) use (&$seenInput): string {
            $seenInput = $userInput;

            return 'Seed.';
        })
        ->inputRows(Rows::generate(3)->userInput(['topic' => 'birds']))
        ->resultsTo(Create::records())
        ->runInline();

    expect($seenInput)->toBe(['topic' => 'birds']);
    SolarisAgent::assertPrompted(fn ($prompt) => $prompt->contains('Generate 3 records.'));
});

it('passes Inline completion handlers and failure report to the tracked run', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'A']]))
        ->runInline(Inline::make()->track()->onCompletion([RecordingHandler::class])->failureReport(false));

    $run = SolarisBatchRun::find($summary->runId);

    expect(RecordingHandler::$received)->toHaveCount(1)
        ->and($run->meta['completionHandlers'])->toBe([RecordingHandler::class])
        ->and($run->meta['attach_failure_report'])->toBeFalse();
});

it('accepts every source type sourceRecords() accepted', function (Closure $source) {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from($source()))
        ->resultsTo(Create::records())
        ->responseGenerator(fn (array $batch): BatchResponse => BatchResponse::fromArray([
            'records' => array_map(fn (int $i): array => ['_index' => $i, 'name' => "N{$i}"], array_keys($batch)),
            'failed' => [],
        ]))
        ->runInline();

    expect($summary->succeeded)->toBe(2);
})->with([
    'array' => fn () => [['name' => 'a'], ['name' => 'b']],
    'collection' => fn () => collect([['name' => 'a'], ['name' => 'b']]),
    'generator' => fn () => (function () {
        yield ['name' => 'a'];
        yield ['name' => 'b'];
    })(),
    'eloquent collection' => function () {
        SeedCategory::create(['name' => 'a']);
        SeedCategory::create(['name' => 'b']);

        return SeedCategory::all();
    },
    'builder' => function () {
        SeedCategory::create(['name' => 'a']);
        SeedCategory::create(['name' => 'b']);

        return SeedCategory::query();
    },
]);

// ── Validation rules ─────────────────────────────────────────────────

it('throws when resultsTo() is called twice', function () {
    $generator = AiGenerator::make()->resultsTo(Create::records());

    expect(fn () => $generator->resultsTo(Create::records()))
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: a run has one results destination; ->resultsTo() was already called.')
        ->and(fn () => AiGenerator::make()->resultsTo(Create::records())->resultsTo(Update::records()))
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: a run has one results destination; ->resultsTo() was already called.');
});

it('throws when inputRows() is called twice', function () {
    $generator = AiGenerator::make()->inputRows(Rows::generate(1));

    expect(fn () => $generator->inputRows(Rows::from([])))
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: a run has one set of input rows; ->inputRows() was already called.');
});

it('throws when inputRows() has no destination', function () {
    SolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->inputRows() needs ->resultsTo(); rows have nowhere to go.')
        ->and(fn () => AiGenerator::make()
            ->forModel(SeedCategory::class)
            ->inputRows(Rows::generate(2))
            ->runQueued())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->inputRows() needs ->resultsTo(); rows have nowhere to go.');

    SolarisAgent::assertNeverPrompted();
});

it('throws when a destination has no forModel()', function (Create|Update $destination, bool $queued) {
    $generator = AiGenerator::make()
        ->schema(fn ($s) => ['t' => $s->string()])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo($destination);

    expect(fn () => $queued ? $generator->runQueued() : $generator->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->resultsTo(Create::records() | Update::records()) requires ->forModel().');
})->with([
    'create inline' => [fn () => Create::records(), false],
    'update inline' => [fn () => Update::records(), false],
    'create queued' => [fn () => Create::records(), true],
]);

it('throws when Update has generated rows or no rows', function (?Closure $rows, bool $queued) {
    $generator = AiGenerator::make()->forModel(SeedCategory::class)->resultsTo(Update::records());

    if ($rows !== null) {
        $generator->inputRows($rows());
    }

    expect(fn () => $queued ? $generator->runQueued() : $generator->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->resultsTo(Update::records()) needs ->inputRows(Rows::from(...)); without source rows there is nothing to update.');
})->with([
    'generated rows inline' => [fn () => Rows::generate(2), false],
    'no rows inline' => [null, false],
    'no rows queued' => [null, true],
]);

it('creates one record when Create has no inputRows', function () {
    SolarisAgent::fake([['records' => [['_index' => 0, 'name' => 'Only']], 'failed' => []]]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->prompt('Seed one.')
        ->resultsTo(Create::records())
        ->runInline();

    expect($summary)->toBeInstanceOf(BatchSummary::class)
        ->and($summary->succeeded)->toBe(1)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['Only']);
    SolarisAgent::assertPrompted(fn ($prompt) => $prompt->contains('Generate 1 records.'));
});

it('throws when forModel() and schema() are both set on a batch run', function (Closure $rows, bool $queued) {
    SolarisAgent::fake()->preventStrayPrompts();
    Bus::fake();

    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->schema(fn ($s) => ['t' => $s->string()])
        ->inputRows($rows())
        ->resultsTo(Create::records());

    expect(fn () => $queued ? $generator->runQueued() : $generator->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->forModel() and ->schema() both define the response schema; use one.');

    SolarisAgent::assertNeverPrompted();
    Bus::assertNothingBatched();
})->with([
    'records loop inline' => [fn () => Rows::from([['name' => 'a']]), false],
    'from scratch inline' => [fn () => Rows::generate(1), false],
    'records loop queued' => [fn () => Rows::from([['name' => 'a']]), true],
]);

it('rejects conversational() on a batch run', function (Closure $configure, bool $queued) {
    $generator = $configure(AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->conversational());

    expect(fn () => $queued ? $generator->runQueued() : $generator->runInline())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->conversational() is only supported on a single call, not on a batch run. Remove ->inputRows() / ->resultsTo(), or ->conversational().');
})->with([
    'rows and destination' => [fn (AiGenerator $g) => $g->inputRows(Rows::generate(2))->resultsTo(Create::records()), false],
    'destination only' => [fn (AiGenerator $g) => $g->resultsTo(Update::records()), false],
    'rows only' => [fn (AiGenerator $g) => $g->inputRows(Rows::from([['name' => 'a']])), false],
    'queued' => [fn (AiGenerator $g) => $g->inputRows(Rows::generate(2))->resultsTo(Create::records()), true],
]);

it('throws when queued without a write destination', function () {
    expect(fn () => AiGenerator::make()
        ->prompt('P')
        ->schema(fn ($s) => ['t' => $s->string()])
        ->runQueued())
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->runQueued() needs ->resultsTo(Create::records() | Update::records()); a single call cannot be queued.')
        ->and(fn () => AiGenerator::make()
            ->prompt('P')
            ->schema(fn ($s) => ['t' => $s->string()])
            ->runQueued(Queued::make()))
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->runQueued() needs ->resultsTo(Create::records() | Update::records()); a single call cannot be queued.');
});

it('throws when Inline options are passed to a single call', function () {
    SolarisAgent::fake()->preventStrayPrompts();

    expect(fn () => AiGenerator::make()
        ->prompt('P')
        ->schema(fn ($s) => ['t' => $s->string()])
        ->runInline(Inline::make()))
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: run options (Inline) only apply to a run with ->resultsTo(); this is a single call.');

    SolarisAgent::assertNeverPrompted();
});

it('keeps runInline() with no options (or null) as the single-call form', function () {
    SolarisAgent::fake([['t' => 'x']]);

    $result = AiGenerator::make()
        ->prompt('P')
        ->schema(fn ($s) => ['t' => $s->string()])
        ->runInline(null);

    expect($result)->toBeInstanceOf(GenerationResult::class)
        ->and($result->data['t'])->toBe('x');
});

it('checks the rules in the specified order', function (Closure $build, string $message) {
    expect(fn () => $build())->toThrow(InvalidArgumentException::class, $message);
})->with([
    // 8 before 7
    'conversational over both schemas' => [fn () => AiGenerator::make()
        ->forModel(SeedCategory::class)->schema(fn ($s) => ['t' => $s->string()])->conversational()
        ->inputRows(Rows::generate(1))->resultsTo(Create::records())->runInline(),
        'conversational() is only supported on a single call'],
    // 7 before 3
    'both schemas over rows without destination' => [fn () => AiGenerator::make()
        ->forModel(SeedCategory::class)->schema(fn ($s) => ['t' => $s->string()])
        ->inputRows(Rows::from([['name' => 'a']]))->runInline(),
        'both define the response schema'],
    // 3 before 10
    'rows without destination over inline options' => [fn () => AiGenerator::make()
        ->inputRows(Rows::from([['name' => 'a']]))->runInline(Inline::make()),
        'rows have nowhere to go'],
    // 3 before 9
    'rows without destination over queued without destination' => [fn () => AiGenerator::make()
        ->inputRows(Rows::from([['name' => 'a']]))->runQueued(),
        'rows have nowhere to go'],
    // 4 before 5
    'no forModel over update without rows' => [fn () => AiGenerator::make()
        ->resultsTo(Update::records())->runInline(),
        'requires ->forModel()'],
    // 5 before closure-sanitizer guard
    'update without rows over queued closure sanitizer' => [fn () => AiGenerator::make()
        ->forModel(SeedCategory::class)->sanitize(fn (string $v): string => $v)
        ->resultsTo(Update::records())->runQueued(),
        'nothing to update'],
]);

// ── Review focus ─────────────────────────────────────────────────────

it('tracks a Builder-sourced run with the right total', function () {
    SeedCategory::create(['name' => 'a']);
    SeedCategory::create(['name' => 'b']);
    SeedCategory::create(['name' => 'c']);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::query()))
        ->resultsTo(Create::records())
        ->responseGenerator(runApiResponse([]))
        ->runInline(Inline::make()->track());

    expect(SolarisBatchRun::find($summary->runId)->total)->toBe(3);
});

it('updates an Eloquent collection on the primary key', function () {
    $one = SeedCategory::create(['name' => 'old-1']);
    $two = SeedCategory::create(['name' => 'old-2']);

    $keys = null;

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from(SeedCategory::query()->whereKey([$one->id, $two->id])->get()))
        ->resultsTo(Update::records())
        ->responseGenerator(function (array $batch) use (&$keys, $one, $two): BatchResponse {
            $keys = array_map(fn ($model) => $model->getKey(), $batch);

            // Reversed order: reconciliation must match on the key, not the position.
            return BatchResponse::fromArray(['records' => [
                ['id' => $two->id, 'name' => 'new-2'],
                ['id' => $one->id, 'name' => 'new-1'],
            ], 'failed' => []]);
        })
        ->runInline();

    expect($summary->succeeded)->toBe(2)
        ->and($keys)->toEqualCanonicalizing([$one->id, $two->id])
        ->and($one->fresh()->name)->toBe('new-1')
        ->and($two->fresh()->name)->toBe('new-2')
        ->and(SeedCategory::count())->toBe(2);
});

it('uses default run options without an Inline', function () {
    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'A']]))
        ->runInline();

    expect($summary->runId)->toBeNull()
        ->and(SolarisBatchRun::count())->toBe(0)
        ->and(RecordingHandler::$received)->toBe([]);

    // Tracking only (no other option) keeps the failure report on and no handlers.
    $tracked = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'b']]))
        ->resultsTo(Create::records())
        ->responseGenerator(runApiResponse([['_index' => 0, 'name' => 'B']]))
        ->runInline(Inline::make()->track());

    $run = SolarisBatchRun::find($tracked->runId);
    expect($run->meta['attach_failure_report'])->toBeTrue()
        ->and($run->meta['completionHandlers'])->toBe([]);
});

it('passes a queued failure report switch to the run config', function () {
    Bus::fake();

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runQueued(Queued::make()->failureReport(false)->onCompletion([RecordingHandler::class]));

    expect($run->meta['attach_failure_report'])->toBeFalse()
        ->and($run->meta['completionHandlers'])->toBe([RecordingHandler::class]);

    $default = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->runQueued();

    expect($default->meta['attach_failure_report'])->toBeTrue();
});
