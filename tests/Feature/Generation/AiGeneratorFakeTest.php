<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Prompts\AgentPrompt;
use PHPUnit\Framework\AssertionFailedError;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\GenerationResult;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Queued;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Testing\FakeRouter;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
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

    config()->set('queue.batching.database', config('database.default'));
    if (! Schema::hasTable('job_batches')) {
        foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_jobs_table.php') as $file) {
            (include $file)->up();
        }
    }
});

afterEach(function () {
    FakeRouter::reset();
    Schema::dropIfExists('seed_categories');
    foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function fakeTestRows(): Rows
{
    return Rows::from([['name' => 'a'], ['name' => 'b']]);
}

// ── Inline ──────────────────────────────────────────────────────

it('answers a headless batched run', function () {
    $fake = AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']],
        'failed' => [],
    ]);

    $summary = AiGenerator::make()
        ->prompt('Upper-case them.')
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows())
        ->resultsTo(Create::records())
        ->runInline();

    expect($fake)->toBeInstanceOf(AiGeneratorFake::class)
        ->and($summary->succeeded)->toBe(2)
        ->and(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B']);
    $fake->assertCalledTimes(1);
    $fake->assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Upper-case them.')
        && str_contains($prompt->prompt, '## Records')
        && str_contains($prompt->prompt, '"name": "b"'));
});

it('answers a headless one-call-per-row run, one response per row', function () {
    $fake = AiGenerator::fakeEach([['name' => 'A'], ['name' => 'B']]);

    $summary = AiGenerator::make()
        ->prompt('Upper-case it.')
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows()->onePerCall())
        ->resultsTo(Create::records())
        ->runInline();

    expect($summary->succeeded)->toBe(2)
        ->and(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B']);
    $fake->assertCalledTimes(2);
    $fake->assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "## Record\n"));
});

it('answers a headless single call and records its attachments', function () {
    $fake = AiGenerator::fake(['t' => 'faked']);
    $file = Document::fromString('x', 'text/plain');

    $result = AiGenerator::make()
        ->prompt('Write a title.')
        ->schema(fn ($s) => ['t' => $s->string()])
        ->attachments([$file])
        ->runInline();

    expect($result)->toBeInstanceOf(GenerationResult::class)
        ->and($result->data)->toBe(['t' => 'faked'])
        ->and($fake->calls()[0]['attachments'])->toBe([$file]);
    $fake->assertCalled();
});

it('fails every call under fakeError()', function () {
    AiGenerator::fakeError('provider down');

    expect(fn () => AiGenerator::make()
        ->prompt('P')
        ->schema(fn ($s) => ['t' => $s->string()])
        ->runInline())
        ->toThrow(AiException::class, 'provider down');
});

it('fails the call once a fakeEach() queue runs out, and the test on reset', function () {
    AiGenerator::fakeEach([]);

    expect(fn () => AiGenerator::make()
        ->prompt('P')
        ->schema(fn ($s) => ['t' => $s->string()])
        ->runInline())
        ->toThrow(AiException::class, 'fakeEach queue exhausted');

    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'AiGenerator fakeEach queue exhausted');
    expect(FakeRouter::isActive())->toBeFalse();
});

it('fails the test on the fake reset when a swallowed call ran out of responses', function () {
    AiGenerator::fakeEach([]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows())
        ->resultsTo(Create::records())
        ->runInline();

    expect($summary->failed)->toBe(2);
    expect(fn () => AiGeneratorFake::reset())->toThrow(AssertionFailedError::class, 'fakeEach queue exhausted');
});

it('does not fail on reset when the queue was used up exactly', function () {
    AiGenerator::fakeEach([['t' => 'x']]);

    AiGenerator::make()->prompt('P')->schema(fn ($s) => ['t' => $s->string()])->runInline();

    AiGeneratorFake::reset();
    expect(FakeRouter::isActive())->toBeFalse();
});

it('records the call details the generator resolved', function () {
    $fake = AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);

    AiGenerator::make()
        ->eventSource('headless-import')
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows()->userInput(['tone' => 'dry', 'empty' => '']))
        ->resultsTo(Create::records())
        ->runInline();

    expect($fake->calls()[0]['name'])->toBe('headless-import')
        ->and($fake->calls()[0]['userInput'])->toBe(['tone' => 'dry', 'empty' => ''])
        ->and($fake->calls()[0]['rows'])->toBe([['name' => 'a', '_index' => 0], ['name' => 'b', '_index' => 1]]);
});

it('does not answer a headless run with an action fake only, and fails the test on reset', function () {
    AiGenerateAction::fake(['t' => 'action']);

    expect(fn () => AiGenerator::make()
        ->prompt('P')
        ->schema(fn ($s) => ['t' => $s->string()])
        ->runInline())
        ->toThrow(AiException::class, 'No Solaris fake for '.AiGenerator::class);
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.AiGenerator::class);
});

// ── Review Focus 4: Throwable entries run the real retries ──────

it('consumes a Throwable fakeEach() entry through the real inline retry', function () {
    $fake = AiGenerator::fakeEach([
        RateLimitedException::forProvider('openai', 429),
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    $summary = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows())
        ->resultsTo(Create::records())
        ->runInline(Inline::make()->retries(1));

    expect($summary->succeeded)->toBe(2)->and($summary->failed)->toBe(0);
    $fake->assertCalledTimes(2);
    Sleep::assertSleptTimes(1);
});

it('consumes a Throwable fakeEach() entry through the real retry on the worker', function () {
    config()->set('queue.default', 'sync');
    $fake = AiGenerator::fakeEach([
        RateLimitedException::forProvider('openai', 429),
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows())
        ->resultsTo(Create::records())
        ->runQueued(Queued::make()->retries(1));

    expect($run->refresh()->succeeded)->toBe(2)->and($run->failed)->toBe(0);
    $fake->assertCalledTimes(2);
});

// ── Review Focus 3: a headless queued run is the generator's ───

it('answers a headless queued run on the sync queue', function () {
    config()->set('queue.default', 'sync');
    $fake = AiGenerator::fake([
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->prompt('Upper-case them.')
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows())
        ->resultsTo(Create::records())
        ->runQueued();

    expect($run->refresh()->succeeded)->toBe(2)
        ->and(SeedCategory::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B']);
    $fake->assertCalledTimes(1);
    $fake->assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Upper-case them.')
        && str_contains($prompt->prompt, '## Records')
        && str_contains($prompt->prompt, '"name": "b"'));
});

it('does not answer a headless queued run with the action fake', function () {
    config()->set('queue.default', 'sync');
    AiGenerateAction::fake([
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']],
        'failed' => [],
    ]);

    $run = AiGenerator::make()
        ->forModel(SeedCategory::class)
        ->inputRows(fakeTestRows())
        ->resultsTo(Create::records())
        ->runQueued();

    expect($run->refresh()->succeeded)->toBe(0)
        ->and($run->failed)->toBe(2)
        ->and(SeedCategory::count())->toBe(0);
    expect(SolarisBatchProblem::query()->where('batch_run_id', $run->id)->pluck('reason')->all())
        ->each->toContain('No Solaris fake for '.AiGenerator::class);
    AiGenerateAction::assertNotCalled();
    expect($run)->toBeInstanceOf(SolarisBatchRun::class);
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.AiGenerator::class);
});

// ── Static assertions on AiGenerator ────────────────────────────

it('asserts headless calls statically on AiGenerator', function () {
    AiGenerator::assertNotCalled();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    $file = Document::fromString('x', 'text/plain');

    AiGenerator::make()
        ->prompt('Upper-case them.')
        ->forModel(SeedCategory::class)
        ->attachments([$file])
        ->inputRows(fakeTestRows()->userInput(['tone' => 'dry']))
        ->resultsTo(Create::records())
        ->runInline();

    AiGenerator::assertCalled();
    AiGenerator::assertCalledTimes(1);
    AiGenerator::assertCalledWithUserInput(fn (array $input): bool => $input === ['tone' => 'dry']);
    AiGenerator::assertCalledWithAttachments(fn (array $attachments): bool => $attachments === [$file]);
    AiGenerator::assertCalledWithRows(fn (array $rows): bool => array_column($rows, 'name') === ['a', 'b']);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Upper-case them.'));

    expect(fn () => AiGenerator::assertNotCalled())->toThrow(AssertionFailedError::class)
        ->and(fn () => AiGenerator::assertCalledTimes(2))->toThrow(AssertionFailedError::class)
        ->and(fn () => AiGenerator::assertCalledWithUserInput(fn (array $input): bool => false))
        ->toThrow(AssertionFailedError::class, 'No AiGenerator call matched the userInput callback.')
        ->and(fn () => AiGenerator::assertCalledWithAttachments(fn (array $attachments): bool => false))
        ->toThrow(AssertionFailedError::class, 'No AiGenerator call matched the attachments callback.')
        ->and(fn () => AiGenerator::assertCalledWithRows(fn (array $rows): bool => false))
        ->toThrow(AssertionFailedError::class, 'No AiGenerator call matched the rows callback.')
        ->and(fn () => AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Not in the prompt.')))
        ->toThrow(AssertionFailedError::class, 'An expected AiGenerator prompt was not received.');
});

it('fails the static AiGenerator assertions without a call', function () {
    AiGenerator::fake(['t' => 'x']);

    expect(fn () => AiGenerator::assertCalled())->toThrow(AssertionFailedError::class, 'Expected AiGenerator to be called')
        ->and(fn () => AiGenerator::assertCalledWithRows(fn (array $rows): bool => true))
        ->toThrow(AssertionFailedError::class, 'Expected AiGenerator to be called');
});
