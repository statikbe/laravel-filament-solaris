<?php

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\LocalImage;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Contracts\StagedRunConfigurator;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Handle;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\Sanitizer;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunConfig;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\LookupTool;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingAfterWritten;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingRowHandler;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
    RecordingRowHandler::reset();
    RecordingStagedRunConfigurator::reset();
    RecordingAfterWritten::$received = [];

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require __DIR__.'/../../../vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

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
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function rebuiltRowAt(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

/** Comment on the row at `$position` and let the fake refine it to `$fields`. */
function refineRebuiltRow(AiGenerator $generator, SolarisBatchRun $run, int $position, array $fields): void
{
    $row = rebuiltRowAt($run, $position);
    $row->addDraftComment('Change it');

    AiGenerator::fake(['records' => [['_row' => $row->id, ...$fields]], 'failed' => []]);

    $generator->refine($run);
}

function rebuiltVerdictSchema(): Closure
{
    return fn (JsonSchemaTypeFactory $s): array => ['verdict' => $s->string()->required()];
}

function usesLookupTool(AgentPrompt $prompt): bool
{
    return collect($prompt->tools ?? [...$prompt->agent->tools()])->contains(fn ($tool) => $tool instanceof LookupTool);
}

// ── Round trip: stage → fromStagedRun → refine / commit ──────────

it('rebuilds a create run that refines with the stored prompt and writes like the original', function () {
    AiGenerator::fakeEach([
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b'], ['name' => 'c']])->perCall(2)->userInput(['tone' => 'formal']))
        ->resultsTo(Create::records()->afterWritten(RecordingAfterWritten::class))
        ->stageInline();

    $generator = AiGenerator::fromStagedRun($run);

    refineRebuiltRow($generator, $run, 1, ['name' => 'B refined']);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->agent->instructions(), 'Name the categories.')
        && str_contains($prompt->agent->instructions(), '"tone": "formal"'));

    $summary = $generator->commit($run);

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B refined', 'C'])
        ->and($summary->succeeded)->toBe(3)
        ->and(RecordingAfterWritten::$received)->toHaveCount(3)
        ->and($run->fresh()->stagedRecords()->count())->toBe(0);
});

it('rebuilds an update run over model rows, refined in chunks of the staging call size', function () {
    $a = SeedCategory::create(['name' => 'a']);
    $b = SeedCategory::create(['name' => 'b']);

    AiGenerator::fake(['records' => [['id' => $a->id, 'description' => 'about a'], ['id' => $b->id, 'description' => 'about b']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Describe.')
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from(SeedCategory::query()->orderBy('id'))->context(['name']))
        ->resultsTo(Update::records())
        ->stageInline();

    $generator = AiGenerator::fromStagedRun($run);

    refineRebuiltRow($generator, $run, 0, ['description' => 'all about a']);

    // The refine turn shows the staged row's context columns, as staging did.
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('"name": "a"'));

    $summary = $generator->commit($run);

    expect($a->fresh()->description)->toBe('all about a')
        ->and($b->fresh()->description)->toBe('about b')
        ->and($summary->succeeded)->toBe(2);
});

it('rebuilds a handle run with a handler class and a custom schema', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class)->tries(2))
        ->stageInline();

    $generator = AiGenerator::fromStagedRun($run);

    refineRebuiltRow($generator, $run, 1, ['verdict' => 'reconsidered']);
    $summary = $generator->commit($run);

    expect(RecordingRowHandler::$received)->toHaveCount(2)
        ->and(RecordingRowHandler::$received[0]->output)->toBe(['verdict' => 'ok'])
        ->and(RecordingRowHandler::$received[1]->output)->toBe(['verdict' => 'reconsidered'])
        ->and(RecordingRowHandler::$received[1]->source)->toBe(['name' => 'b'])
        ->and(RecordingRowHandler::$received[1]->index)->toBe(1)
        ->and($summary->succeeded)->toBe(2);
});

it('rebuilds a one-call-per-row run and refines one row per call', function () {
    AiGenerator::fakeEach([['name' => 'A'], ['name' => 'B']]);

    $run = AiGenerator::make()
        ->prompt('Name it.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->onePerCall())
        ->resultsTo(Create::records())
        ->stageInline();

    $generator = AiGenerator::fromStagedRun($run);

    rebuiltRowAt($run, 0)->addDraftComment('Longer');
    rebuiltRowAt($run, 1)->addDraftComment('Longer');

    AiGenerator::fakeEach([
        ['records' => [['_row' => rebuiltRowAt($run, 0)->id, 'name' => 'A long']], 'failed' => []],
        ['records' => [['_row' => rebuiltRowAt($run, 1)->id, 'name' => 'B long']], 'failed' => []],
    ]);
    $generator->refine($run);

    AiGenerator::assertCalledTimes(2);

    $generator->commit($run);

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A long', 'B long']);
});

it('stores a from-scratch closure prompt as the text staging resolved', function () {
    AiGenerator::fake(['records' => [['name' => 'A'], ['name' => 'B']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt(fn (array $userInput): string => 'Invent '.$userInput['topic'].' categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::generate(2)->userInput(['topic' => 'garden']))
        ->resultsTo(Create::records())
        ->stageInline();

    $generator = AiGenerator::fromStagedRun($run);

    refineRebuiltRow($generator, $run, 0, ['name' => 'Roses']);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->agent->instructions(), 'Invent garden categories.'));

    $generator->commit($run);

    expect(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['Roses', 'B']);
});

it('restores sanitizer classes and the provider settings', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Name.')
        ->provider('openai', 'gpt-4o-mini')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->sanitizeField('name', new StripTagsSanitizer)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline();

    $generator = AiGenerator::fromStagedRun($run);

    refineRebuiltRow($generator, $run, 0, ['name' => '<b>Bold</b>']);

    expect(rebuiltRowAt($run, 0)->proposed)->toBe(['name' => 'Bold']);

    AiGeneratorFake::getInstance()->assertCalled();
    expect(collect(AiGeneratorFake::getInstance()->calls())->last()['model'])->toBe('gpt-4o-mini');
});

it('rebuilds the inline options: AI-call retries and completion handlers', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Name.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->stageInline(Inline::make()->retries(2, [1])->failureReport(false));

    $options = AiGenerator::stagedRunOptions($run);

    expect($options->getRetries())->toBe(2)
        ->and($options->getBackoff())->toBe([1])
        ->and($options->attachesFailureReport())->toBeFalse();
});

// ── Configurator ─────────────────────────────────────────────────

it('applies the configurator: tools, a closure handler and a closure sanitizer', function () {
    $handled = [];

    RecordingStagedRunConfigurator::$configure = function (AiGenerator $generator) use (&$handled): AiGenerator {
        return $generator
            ->tools([new LookupTool])
            ->sanitize(fn (string $value): string => strtoupper($value))
            ->resultsTo(Handle::using(function (RowResult $row) use (&$handled): void {
                $handled[] = $row->output;
            }));
    };

    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok'], ['_index' => 1, 'verdict' => 'ok']], 'failed' => []]);

    $original = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->tools([new LookupTool])
        ->sanitize(fn (string $value): string => strtoupper($value))
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class);

    $original->ensureRebuildableFromRun();
    $run = $original->stageInline();

    $generator = AiGenerator::fromStagedRun($run);

    expect(RecordingStagedRunConfigurator::$configuredRuns)->toBe([$run->id])
        ->and($generator->getReviewConfigurator())->toBe(RecordingStagedRunConfigurator::class);

    refineRebuiltRow($generator, $run, 0, ['verdict' => 'better']);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Change it') && usesLookupTool($prompt));
    expect(rebuiltRowAt($run, 0)->proposed)->toBe(['verdict' => 'BETTER']);

    $generator->commit($run);

    expect($handled)->toBe([['verdict' => 'BETTER'], ['verdict' => 'OK']]);
});

it('rejects a generator with closures and no configurator, pointing to reviewUsing()', function (Closure $configure, string $part) {
    $generator = $configure(AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']])));

    expect(fn () => $generator->ensureRebuildableFromRun())
        ->toThrow(InvalidArgumentException::class, $part)
        ->and(fn () => $generator->ensureRebuildableFromRun())
        ->toThrow(InvalidArgumentException::class, '->reviewUsing(');
})->with([
    'closure handler' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(fn () => null)), 'a closure handler'],
    'closure retryWhen' => [fn (AiGenerator $g) => $g->resultsTo(Handle::using(RecordingRowHandler::class)->retryWhen(fn () => true)), 'a closure retryWhen'],
    'closure sanitizer' => [fn (AiGenerator $g) => $g->sanitize(fn (string $v): string => $v)->resultsTo(Handle::using(RecordingRowHandler::class)), 'a closure sanitizer'],
    'tools' => [fn (AiGenerator $g) => $g->tools([new LookupTool])->resultsTo(Handle::using(RecordingRowHandler::class)), 'tools'],
    'closure prompt over rows' => [fn (AiGenerator $g) => $g->prompt(fn (array $rows): string => 'x')->resultsTo(Handle::using(RecordingRowHandler::class)), 'a closure prompt'],
]);

it('accepts a generator without closures, and one with closures and a configurator', function () {
    $plain = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class));

    $configured = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class);

    $plain->ensureRebuildableFromRun();
    $configured->ensureRebuildableFromRun();

    expect(true)->toBeTrue();
});

it('rejects a closure completion message even with a configurator', function () {
    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->reviewUsing(RecordingStagedRunConfigurator::class);

    expect(fn () => $generator->ensureRebuildableFromRun(Inline::make()->completionMessage(fn () => 'done')))
        ->toThrow(InvalidArgumentException::class, 'a closure completionMessage');
});

it('still stages a closure run inline, but refuses to rebuild it from the run', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn () => null))
        ->stageInline();

    expect($run->stagedRecords()->count())->toBe(1)
        ->and($run->meta['review']['restore'])->toBe(['a closure handler'])
        ->and(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class, '->reviewUsing(');
});

it('still stages a run whose sanitizer object cannot be serialised, and blocks its rebuild', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $sanitizer = new class implements Sanitizer
    {
        public Closure $inner;

        public function __construct()
        {
            $this->inner = fn (string $v): string => $v;
        }

        public function sanitize(string $value): string
        {
            return ($this->inner)($value);
        }
    };

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->sanitize($sanitizer)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageInline();

    expect($run->stagedRecords()->count())->toBe(1)
        ->and($run->meta['review']['config'])->toBeNull()
        ->and($run->meta['review']['blockers'])->toBe(['a config that cannot be stored (Exception)'])
        ->and(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class, 'a config that cannot be stored');
});

it('requires the configurator to restore a destination it was not stored with', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageInline();

    expect(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class, '->resultsTo(');
});

it('refuses a run without a stored config', function () {
    $run = SolarisBatchRun::start('x', null, null, 0, [], [], true, false, null);

    expect(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class, 'no stored generator config');
});

it('rejects a configurator class that does not implement the contract', function (string $class) {
    expect(fn () => AiGenerator::make()->reviewUsing($class))
        ->toThrow(InvalidArgumentException::class, StagedRunConfigurator::class);
})->with([
    'not a configurator' => [RecordingRowHandler::class],
    'no such class' => ['App\\Missing\\Configurator'],
]);

it('refuses a tampered configurator class in the run meta', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->stageInline();

    $meta = $run->meta;
    $meta['review']['configurator'] = RecordingRowHandler::class;
    $run->update(['meta' => $meta]);

    expect(fn () => AiGenerator::fromStagedRun($run->fresh()))->toThrow(InvalidArgumentException::class, 'does not match');
});

it('refuses a run whose meta configurator differs from the one in its encrypted config', function (?string $staged, ?string $tampered) {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $generator = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class));

    $run = ($staged === null ? $generator : $generator->reviewUsing($staged))->stageInline();

    $meta = $run->meta;
    $meta['review']['configurator'] = $tampered;
    $run->update(['meta' => $meta]);

    expect(fn () => AiGenerator::fromStagedRun($run->fresh()))->toThrow(InvalidArgumentException::class, 'does not match');
    expect(RecordingStagedRunConfigurator::$configuredRuns)->toBe([]);
})->with([
    'configurator added' => [null, RecordingStagedRunConfigurator::class],
    'configurator removed' => [RecordingStagedRunConfigurator::class, null],
]);

it('checks the parts to restore from the encrypted config, not the meta copy', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->sanitize(fn (string $v): string => strip_tags($v))
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->stageInline();

    $meta = $run->meta;
    $meta['review']['restore'] = [];
    $run->update(['meta' => $meta]);

    expect(fn () => AiGenerator::fromStagedRun($run->fresh()))->toThrow(InvalidArgumentException::class, 'a closure sanitizer');
});

it('stores the configurator inside the encrypted config', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(RecordingRowHandler::class))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageInline();

    expect(Crypt::decrypt($run->meta['review']['config'])->configurator)->toBe(RecordingStagedRunConfigurator::class);
});

// ── Stored meta ──────────────────────────────────────────────────

it('stores a JSON-safe review meta with an encrypted closure-free config, next to the staging meta', function () {
    AiGenerator::fake(['records' => [['_index' => 0, 'verdict' => 'ok']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Check.')
        ->schema(rebuiltVerdictSchema())
        ->sanitize(fn (string $v): string => $v)
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Handle::using(fn () => null))
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageInline();

    $meta = $run->fresh()->meta;
    $config = Crypt::decrypt($meta['review']['config']);

    expect($meta['staging']['columns'])->toBe(['verdict'])
        ->and(json_encode($meta, JSON_THROW_ON_ERROR))->toBeString()
        ->and($meta['review']['configurator'])->toBe(RecordingStagedRunConfigurator::class)
        ->and($meta['review']['restore'])->toBe(['a closure sanitizer', 'a closure handler'])
        ->and($meta['review']['blockers'])->toBe([])
        ->and($config)->toBeInstanceOf(StagedRunConfig::class)
        ->and($config->prompt)->toBe('Check.')
        ->and($config->destinationStored)->toBeFalse()
        ->and($config->sanitizer)->toBeNull()
        ->and($config->run->runId)->toBe($run->id)
        ->and(serialize($config))->toBeString();
});

it('gives the configurator contract a canReview() hook', function () {
    $user = Mockery::mock(Authenticatable::class);
    $run = SolarisBatchRun::start('x', null, null, 0, [], [], true, false, null);

    expect((new RecordingStagedRunConfigurator)->canReview($user, $run))->toBeFalse();
});

it('sends the local attachments a configurator restores with a comment (spec 69)', function () {
    $photo = new LocalImage(__FILE__, 'image/png');
    RecordingStagedRunConfigurator::$configure = fn (AiGenerator $generator): AiGenerator => $generator->attachments([$photo]);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Name the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([['name' => 'a']]))
        ->resultsTo(Create::records())
        ->attachments([$photo])
        ->reviewUsing(RecordingStagedRunConfigurator::class)
        ->stageInline();

    AiGeneratorFake::reset();
    refineRebuiltRow(AiGenerator::fromStagedRun($run), $run, 0, ['name' => 'A2']);

    AiGenerator::assertCalledWithAttachments(fn (array $files): bool => $files === [$photo]);
});
