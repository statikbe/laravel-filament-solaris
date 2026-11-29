<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentSolaris\Agents\SolarisAgent;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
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

it('accepts every source type Rows::from() supports', function (Closure $source) {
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

it('reads the Rows object at run time, so edits after inputRows() apply', function () {
    $sizes = [];
    $rows = Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['name' => 'd'], ['name' => 'e']]);

    $generator = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows($rows)
        ->resultsTo(Create::records())
        ->responseGenerator(function (array $batch) use (&$sizes): BatchResponse {
            $sizes[] = count($batch);

            return BatchResponse::fromArray(['records' => [], 'failed' => []]);
        });

    $rows->perCall(2)->userInput(['tone' => 'late']);

    $summary = $generator->runInline(Inline::make()->track());

    expect($sizes)->toBe([2, 2, 1])
        ->and(SolarisBatchRun::find($summary->runId)->meta['userInput'])->toBe(['tone' => 'late']);
});

it('reads context() and userInput() set after inputRows() into the prompts', function () {
    SolarisAgent::fake([
        ['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'B']], 'failed' => []],
    ]);

    $seen = null;
    $source = Rows::from([['name' => 'a', 'slug' => 'secret']]);

    $enrich = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->prompt(function (array $rows, array $userInput) use (&$seen): string {
            $seen = [$rows, $userInput];

            return 'Enrich.';
        })
        ->inputRows($source)
        ->resultsTo(Create::records());

    $source->context(['name'])->userInput(['tone' => 'warm']);
    $enrich->runInline();

    $seenInput = null;
    $generated = Rows::generate(1);

    $seed = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->prompt(function (array $userInput) use (&$seenInput): string {
            $seenInput = $userInput;

            return 'Seed.';
        })
        ->inputRows($generated)
        ->resultsTo(Create::records());

    $generated->userInput(['topic' => 'birds']);
    $seed->runInline();

    expect($seen[0])->toBe([['name' => 'a']])
        ->and($seen[1])->toBe(['tone' => 'warm'])
        ->and($seenInput)->toBe(['topic' => 'birds']);
});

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
    'update queued' => [fn () => Update::records(), true],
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
    'generated rows queued' => [fn () => Rows::generate(2), true],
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
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->runQueued() needs ->resultsTo(Create::records() | Update::records() | Handle::…); a single call cannot be queued.')
        ->and(fn () => AiGenerator::make()
            ->prompt('P')
            ->schema(fn ($s) => ['t' => $s->string()])
            ->runQueued(Queued::make()))
        ->toThrow(InvalidArgumentException::class, 'AiGenerator: ->runQueued() needs ->resultsTo(Create::records() | Update::records() | Handle::…); a single call cannot be queued.');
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

it('has no userInput() setter, so a stale call fails loudly', function () {
    AiGenerator::make()->userInput(['tone' => 'warm']);
})->throws(Error::class);

it('fails loudly when a subclass setUp() still calls userInput()', function () {
    new class extends AiGenerator
    {
        protected function setUp(): void
        {
            $this->userInput(['tone' => 'warm']);
        }
    };
})->throws(Error::class);
