<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\StoredImage;
use Laravel\Ai\Prompts\AgentPrompt;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Generation\Update;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\StripTagsSanitizer;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\StagedRowRefinement;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\Fakes\EchoGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();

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
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/**
 * @param  array<int, array<string, mixed>>  $rows
 */
function refineGenerator(int $perCall = 10, array $rows = []): AiGenerator
{
    return AiGenerator::make()
        ->prompt('Describe the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from($rows)->perCall($perCall))
        ->resultsTo(Create::records());
}

/**
 * A Staged run with the given rows (position = list index).
 *
 * @param  array<int, array<string, mixed>>  $rows
 */
function refineStagedRun(array $rows): SolarisBatchRun
{
    $run = SolarisBatchRun::start('ai-generator', null, null, count($rows), [], [], true, false, null);
    $run->update(['status' => BatchRunStatus::Staged, 'meta' => [...$run->meta, 'staging' => ['columns' => ['name', 'description']]]]);

    foreach ($rows as $position => $row) {
        $run->stagedRecords()->create(['position' => $position, 'source' => ['name' => 'src-'.$position], ...$row]);
    }

    return $run->fresh();
}

function refineRowAt(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

function signInRefineUser(int $id = 1): User
{
    $user = User::query()->find($id) ?? new User;
    $user->id = $id;
    $user->save();
    test()->actingAs($user);

    return $user;
}

it('sends only the commented, non-excluded rows with their input, values and comment', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A', 'description' => 'a'], 'draft_comment' => 'Longer please'],
        ['proposed' => ['name' => 'B', 'description' => 'b']],
        ['proposed' => ['name' => 'C', 'description' => 'c'], 'draft_comment' => 'Skip me', 'status' => StagedRecordStatus::Excluded],
        ['proposed' => null, 'status' => StagedRecordStatus::Failed, 'reason' => 'not a company', 'draft_comment' => 'It is one'],
    ]);
    $a = refineRowAt($run, 0);
    $d = refineRowAt($run, 3);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator()->refine($run, 'Use a formal tone.');

    AiGenerator::assertCalledTimes(1);
    AiGenerator::assertCalledWithRows(fn (array $rows): bool => $rows === [
        ['_row' => $a->id, '_input' => ['name' => 'src-0'], 'name' => 'A', 'description' => 'a', '_comment' => 'Longer please'],
        ['_row' => $d->id, '_input' => ['name' => 'src-3'], '_reason' => 'not a company', '_comment' => 'It is one'],
    ]);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "## Reviewer message\nUse a formal tone.")
        && str_contains($prompt->prompt, '## Records')
        && str_contains($prompt->prompt, '"_row": '.$a->id)
        && ! str_contains($prompt->prompt, 'Skip me')
        && str_contains($prompt->prompt, 'echoing the `_row` field unchanged')
        && str_contains($prompt->agent->instructions(), 'Describe the categories.'));
});

it('leaves the model identity out of a model row\'s input', function () {
    $run = refineStagedRun([
        ['source' => ['name' => 'x'], 'source_type' => SeedCategory::class, 'source_key' => '5', 'proposed' => ['name' => 'X'], 'draft_comment' => 'c'],
    ]);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator()->refine($run, null);

    AiGenerator::assertCalledWithRows(fn (array $rows): bool => $rows[0]['_input'] === ['name' => 'x']);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, '## Reviewer message')
        && ! str_contains($prompt->prompt, 'SeedCategory'));
});

it('chunks the commented rows by the run\'s rows per call', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A'], 'draft_comment' => '1'],
        ['proposed' => ['name' => 'B'], 'draft_comment' => '2'],
        ['proposed' => ['name' => 'C']],
        ['proposed' => ['name' => 'D'], 'draft_comment' => '3'],
    ]);

    $sent = [];
    EchoGeneratorFake::using(function (array $rows) use (&$sent): array {
        $sent[] = array_column($rows, '_comment');

        return ['records' => [], 'failed' => []];
    });

    refineGenerator(perCall: 2)->refine($run, 'm');

    expect($sent)->toBe([['1', '2'], ['3']]);
});

it('updates the proposed values, sanitized, and moves the comment to the history', function () {
    $this->travelTo('2026-12-06 10:00:00');

    $run = refineStagedRun([
        ['proposed' => ['name' => 'A', 'description' => 'old'], 'draft_comment' => 'More detail'],
        ['proposed' => ['name' => 'B', 'description' => 'b']],
    ]);
    $a = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $a->id, 'name' => 'A', 'description' => '<b>new</b> text']], 'failed' => []]);

    $result = refineGenerator()->sanitize(new StripTagsSanitizer)->refine($run, 'm');

    $a->refresh();

    expect($result->is($run))->toBeTrue()
        ->and($a->proposed)->toBe(['name' => 'A', 'description' => 'new text'])
        ->and($a->status)->toBe(StagedRecordStatus::Ready)
        ->and($a->draft_comment)->toBeNull()
        ->and($a->changed_in_turn)->toBe(1)
        ->and($a->comments)->toBe([[
            'text' => 'More detail',
            'sent_at' => now()->toIso8601String(),
            'turn' => 1,
            'outcome' => 'updated',
            'changed' => ['description'],
        ]])
        ->and(refineRowAt($run, 1)->changed_in_turn)->toBeNull()
        ->and($run->fresh()->meta['staging'])->toBe(['columns' => ['name', 'description'], 'turn' => 1, 'calls_with_files' => 1])
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Staged);
});

it('keeps fields the AI left out of a returned record', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A', 'description' => 'a'], 'draft_comment' => 'c']]);
    $a = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => (string) $a->id, 'name' => 'A2', '_comment' => 'c']], 'failed' => []]);

    refineGenerator()->refine($run, null);

    expect($a->refresh()->proposed)->toBe(['name' => 'A2', 'description' => 'a'])
        ->and($a->comments[0]['changed'])->toBe(['name']);
});

it('marks a row the AI could not revise as failed with its reason', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'Make it a company']]);
    $a = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [], 'failed' => [['identifier' => (string) $a->id, 'reason' => 'no company found']]]);

    refineGenerator()->refine($run, null);

    $a->refresh();

    expect($a->status)->toBe(StagedRecordStatus::Failed)
        ->and($a->reason)->toBe('no company found')
        ->and($a->proposed)->toBe(['name' => 'A'])
        ->and($a->changed_in_turn)->toBe(1)
        ->and($a->comments[0])->toMatchArray(['outcome' => 'failed', 'changed' => [], 'reason' => 'no company found']);
});

it('makes a failed row ready and clears its reason when the AI returns it', function () {
    $run = refineStagedRun([['proposed' => null, 'status' => StagedRecordStatus::Failed, 'reason' => 'not a company', 'draft_comment' => 'It is']]);
    $a = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $a->id, 'name' => 'Acme']], 'failed' => []]);

    refineGenerator()->refine($run, null);

    $a->refresh();

    expect($a->status)->toBe(StagedRecordStatus::Ready)
        ->and($a->reason)->toBeNull()
        ->and($a->proposed)->toBe(['name' => 'Acme'])
        ->and($a->comments[0]['changed'])->toBe(['name']);

    // Excluding and including it again restores Ready, not Failed.
    $a->exclude();
    $a->include();

    expect($a->refresh()->status)->toBe(StagedRecordStatus::Ready);
});

it('leaves a row the AI did not answer unchanged, its comment in the history', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A'], 'draft_comment' => 'c1'],
        ['proposed' => ['name' => 'B'], 'draft_comment' => 'c2'],
    ]);
    [$a, $b] = [refineRowAt($run, 0), refineRowAt($run, 1)];

    // An answer for B with an unknown second record, a duplicate and a failure for a row not sent.
    AiGenerator::fake(['records' => [
        ['_row' => $b->id, 'name' => 'B2'],
        ['_row' => $b->id, 'name' => 'B3'],
        ['_row' => 999, 'name' => 'Z'],
    ], 'failed' => [['identifier' => '998', 'reason' => 'x']]]);

    refineGenerator()->refine($run, null);

    $a->refresh();

    expect($a->proposed)->toBe(['name' => 'A'])
        ->and($a->status)->toBe(StagedRecordStatus::Ready)
        ->and($a->draft_comment)->toBeNull()
        ->and($a->changed_in_turn)->toBeNull()
        ->and($a->comments[0])->toMatchArray(['text' => 'c1', 'outcome' => 'no_response', 'changed' => []])
        ->and($b->refresh()->proposed)->toBe(['name' => 'B2'])
        ->and($run->stagedRecords()->count())->toBe(2);
});

it('refuses a turn without commented rows', function (array $rows) {
    $run = refineStagedRun($rows);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    expect(fn () => refineGenerator()->refine($run, 'Do better'))
        ->toThrow(StagedRunException::class, 'Comment on rows, or select rows and comment on them, before submitting the review.');

    AiGenerator::assertNotCalled();
})->with([
    'no comments' => [[['proposed' => ['name' => 'A']]]],
    'blank comment' => [[['proposed' => ['name' => 'A'], 'draft_comment' => '']]],
    'only excluded rows commented' => [[['proposed' => ['name' => 'A'], 'draft_comment' => 'c', 'status' => StagedRecordStatus::Excluded]]],
]);

it('refuses a run that is not staged', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c']]);
    $run->update(['status' => BatchRunStatus::Completed]);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    expect(fn () => refineGenerator()->refine($run, null))
        ->toThrow(StagedRunException::class, 'This run is not awaiting review (status: completed).');

    AiGenerator::assertNotCalled();
});

it('translates the refusal', function () {
    app()->setLocale('nl');

    expect(StagedRunException::nothingToRefine()->getMessage())->toStartWith('Geef commentaar op rijen');
});

it('retries a failed refine call with the run\'s retries', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c']]);
    $a = refineRowAt($run, 0);

    AiGenerator::fakeEach([
        new RateLimitedException('slow down'),
        ['records' => [['_row' => $a->id, 'name' => 'A2']], 'failed' => []],
    ]);

    refineGenerator()->refine($run, null, Inline::make()->retries(1, 0));

    AiGenerator::assertCalledTimes(2);
    expect($a->refresh()->proposed)->toBe(['name' => 'A2']);
});

it('keeps the drafts of the rows not refined when a call fails', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A'], 'draft_comment' => 'c1'],
        ['proposed' => ['name' => 'B'], 'draft_comment' => 'c2'],
    ]);
    [$a, $b] = [refineRowAt($run, 0), refineRowAt($run, 1)];

    AiGenerator::fakeEach([
        ['records' => [['_row' => $a->id, 'name' => 'A2']], 'failed' => []],
        new RuntimeException('provider down'),
    ]);

    expect(fn () => refineGenerator(perCall: 1)->refine($run, null))->toThrow(AiException::class, 'provider down');

    expect($a->refresh()->proposed)->toBe(['name' => 'A2'])
        ->and($a->draft_comment)->toBeNull()
        ->and($b->refresh()->proposed)->toBe(['name' => 'B'])
        ->and($b->draft_comment)->toBe('c2')
        ->and($b->comments)->toBe([]);
});

it('throws on an answer without the batched shape', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c']]);

    AiGenerator::fake(['records' => 'nope']);

    expect(fn () => refineGenerator()->refine($run, null))->toThrow(BatchGenerationException::class);
    expect(refineRowAt($run, 0)->draft_comment)->toBe('c');
});

it('runs every turn in the run\'s one conversation', function () {
    signInRefineUser();

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);

    $run = refineGenerator(rows: [['name' => 'a'], ['name' => 'b']])->stageInline();

    expect($run->conversation_id)->toBeNull();

    AiGeneratorFake::reset();
    [$a, $b] = [refineRowAt($run, 0), refineRowAt($run, 1)];
    $a->addDraftComment('c1');
    $b->addDraftComment('c2');

    AiGenerator::fakeEach([
        ['records' => [['_row' => $a->id, 'name' => 'A2']], 'failed' => []],
        ['records' => [['_row' => $b->id, 'name' => 'B2']], 'failed' => []],
        ['records' => [['_row' => $a->id, 'name' => 'A3']], 'failed' => []],
    ]);

    refineGenerator(perCall: 1)->refine($run->fresh(), 'first');

    $conversationId = $run->fresh()->conversation_id;

    // Two chunks, one conversation: two exchanges of user + assistant.
    expect($conversationId)->toBeString()
        ->and(DB::table('agent_conversations')->count())->toBe(1)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count())->toBe(4);

    $a->refresh()->addDraftComment('again');

    refineGenerator(perCall: 1)->refine($run->fresh(), 'second');

    expect($run->fresh()->conversation_id)->toBe($conversationId)
        ->and(DB::table('agent_conversations')->count())->toBe(1)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count())->toBe(6)
        ->and($a->refresh()->proposed)->toBe(['name' => 'A3'])
        ->and($a->changed_in_turn)->toBe(2)
        ->and(array_column($a->comments, 'turn'))->toBe([1, 2])
        ->and($b->refresh()->changed_in_turn)->toBe(1)
        ->and($run->fresh()->meta['staging']['turn'])->toBe(2);
});

it('sends a from-scratch run\'s rows in one call, its prompt closure getting the user input', function () {
    $run = refineStagedRun([
        ['source' => null, 'proposed' => ['name' => 'A'], 'draft_comment' => '1'],
        ['source' => null, 'proposed' => ['name' => 'B'], 'draft_comment' => '2'],
    ]);
    $received = null;

    AiGenerator::fake(['records' => [], 'failed' => []]);

    AiGenerator::make()
        ->prompt(function (array $userInput) use (&$received): string {
            $received = $userInput;

            return 'Invent categories about '.$userInput['topic'].'.';
        })
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::generate(2)->userInput(['topic' => 'tea']))
        ->resultsTo(Create::records())
        ->refine($run, null);

    AiGenerator::assertCalledTimes(1);
    AiGenerator::assertCalledWithRows(fn (array $rows): bool => count($rows) === 2 && ! array_key_exists('_input', $rows[0]));
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->agent->instructions(), 'Invent categories about tea.'));

    expect($received)->toBe(['topic' => 'tea']);
});

it('sends one row per call for a one-call-per-row run, its prompt closure getting the row inputs', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A'], 'draft_comment' => '1'],
        ['proposed' => ['name' => 'B'], 'draft_comment' => '2'],
    ]);
    $received = [];

    AiGenerator::fake(['records' => [], 'failed' => []]);

    AiGenerator::make()
        ->prompt(function (array $rows) use (&$received): string {
            $received[] = $rows;

            return 'Describe it.';
        })
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::from([])->onePerCall())
        ->resultsTo(Create::records())
        ->refine($run, null);

    AiGenerator::assertCalledTimes(2);
    expect($received)->toBe([[['name' => 'src-0']], [['name' => 'src-1']]]);
});

it('refuses a run staged by another user', function (?int $actingId) {
    signInRefineUser(1);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = refineGenerator(rows: [['name' => 'a']])->stageInline();
    refineRowAt($run, 0)->addDraftComment('c');

    if ($actingId === null) {
        auth()->logout();
    } else {
        signInRefineUser($actingId);
    }

    AiGeneratorFake::reset();
    AiGenerator::fake(['records' => [], 'failed' => []]);

    expect(fn () => refineGenerator()->refine($run->fresh(), null))
        ->toThrow(StagedRunException::class, 'This review belongs to another user.');

    AiGenerator::assertNotCalled();
    expect($run->fresh()->conversation_id)->toBeNull();
})->with([
    'another signed-in user' => [2],
    'nobody signed in' => [null],
]);

it('lets ->forUser() act as the run\'s owner from headless code', function () {
    $owner = signInRefineUser(1);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = refineGenerator(rows: [['name' => 'a']])->stageInline();
    $row = refineRowAt($run, 0);
    $row->addDraftComment('c');
    auth()->logout();

    AiGeneratorFake::reset();
    AiGenerator::fake(['records' => [['_row' => $row->id, 'name' => 'A2']], 'failed' => []]);

    refineGenerator()->forUser($owner)->refine($run->fresh(), null);

    expect($row->refresh()->proposed)->toBe(['name' => 'A2'])
        ->and($run->fresh()->conversation_id)->toBeString();
});

it('refines a run without a user statelessly when nobody acts as a user, storing no conversation', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c']]);
    $row = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $row->id, 'name' => 'A2']], 'failed' => []]);

    refineGenerator()->refine($run, null);

    expect($row->refresh()->proposed)->toBe(['name' => 'A2'])
        ->and($run->fresh()->conversation_id)->toBeNull()
        ->and(DB::table('agent_conversations')->count())->toBe(0);
});

it('refines a run without a user in a conversation of the acting user', function () {
    signInRefineUser(1);

    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c']]);
    $row = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $row->id, 'name' => 'A2']], 'failed' => []]);

    refineGenerator()->refine($run, null);

    $conversation = DB::table('agent_conversations')->where('id', $run->fresh()->conversation_id)->first();

    expect($row->refresh()->proposed)->toBe(['name' => 'A2'])
        ->and($conversation)->not->toBeNull()
        ->and((int) $conversation->participant_id)->toBe(1);
});

it('keeps only the schema fields of a returned record', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c']]);
    $row = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $row->id, 'name' => 'A2', 'description' => 'd', 'slug' => 'invented', '_secret' => 'x', 'is_admin' => true]], 'failed' => []]);

    refineGenerator()->refine($run, null);

    expect($row->refresh()->proposed)->toBe(['name' => 'A2', 'description' => 'd'])
        ->and($row->comments[0]['changed'])->toBe(['name', 'description']);
});

it('keeps a failed row failed when the answer misses a required field', function () {
    $run = refineStagedRun([['proposed' => null, 'status' => StagedRecordStatus::Failed, 'reason' => 'not a company', 'draft_comment' => 'It is']]);
    $row = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $row->id, 'description' => 'only this']], 'failed' => []]);

    AiGenerator::make()
        ->prompt('p')
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from([]))
        ->resultsTo(Create::records())
        ->refine($run, null);

    $row->refresh();

    expect($row->status)->toBe(StagedRecordStatus::Failed)
        ->and($row->reason)->toBe('incomplete answer: missing name')
        ->and($row->proposed)->toBeNull()
        ->and($row->comments[0])->toMatchArray(['outcome' => 'failed', 'changed' => [], 'reason' => 'incomplete answer: missing name']);
});

it('refuses to apply a refine answer once the run was taken out of review meanwhile', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A', 'description' => 'a'], 'draft_comment' => 'Longer please'],
    ]);
    $row = refineRowAt($run, 0);

    // The run is approved (claimed by a commit) while the AI answers.
    EchoGeneratorFake::using(function () use ($run, $row): array {
        SolarisBatchRun::query()->whereKey($run->id)->update(['status' => BatchRunStatus::Processing]);

        return ['records' => [['_row' => $row->id, 'name' => 'A2', 'description' => 'longer']], 'failed' => []];
    });

    expect(fn () => refineGenerator()->refine($run, null))
        ->toThrow(StagedRunException::class, filament_solaris_trans('review.not_staged', ['status' => 'processing']));

    $row->refresh();
    expect($row->proposed)->toBe(['name' => 'A', 'description' => 'a'])
        ->and($row->draft_comment)->toBe('Longer please')
        ->and($run->fresh()->status)->toBe(BatchRunStatus::Processing)
        ->and($run->fresh()->meta['staging'])->not->toHaveKey('turn');
});

it('sends only the context columns of an array row, while commit still writes by the full row', function () {
    $a = SeedCategory::create(['name' => 'a']);
    $received = [];

    $generator = AiGenerator::make()
        ->prompt(function (array $rows) use (&$received): string {
            $received[] = $rows;

            return 'Describe it.';
        })
        ->forModel(SeedCategory::class)
        ->only(['description'])
        ->inputRows(Rows::from([['id' => $a->id, 'name' => 'a', 'secret' => 'hunter2']])->onePerCall()->context(['name']))
        ->resultsTo(Update::records());

    AiGenerator::fakeEach([['description' => 'first']]);
    $run = $generator->stageInline();
    $row = $run->stagedRecords()->sole();
    $row->addDraftComment('Longer please');
    $received = [];

    AiGenerator::fake(['records' => [['_row' => $row->id, 'description' => 'second']], 'failed' => []]);
    $generator->refine($run);

    AiGenerator::assertCalledWithRows(fn (array $rows): bool => $rows[0]['_input'] === ['name' => 'a']);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, 'hunter2')
        && ! str_contains($prompt->agent->instructions(), 'hunter2'));
    expect($received)->toBe([[['name' => 'a']]])
        ->and($row->fresh()->source)->toBe(['id' => $a->id, 'name' => 'a', 'secret' => 'hunter2']);

    $generator->commit($run);

    expect($a->fresh()->description)->toBe('second');
});

// ── Hand edits (spec 63) ─────────────────────────────────────────

it('lists a row\'s hand-edited fields in the records block and tells the AI to keep them', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A', 'description' => 'a'], 'edited_fields' => ['name'], 'draft_comment' => 'Longer'],
        ['proposed' => ['name' => 'B', 'description' => 'b'], 'draft_comment' => 'Shorter'],
    ]);
    [$a, $b] = [refineRowAt($run, 0), refineRowAt($run, 1)];

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator()->refine($run, null);

    AiGenerator::assertCalledWithRows(fn (array $rows): bool => $rows === [
        ['_row' => $a->id, '_input' => ['name' => 'src-0'], 'name' => 'A', 'description' => 'a', '_edited' => ['name'], '_comment' => 'Longer'],
        ['_row' => $b->id, '_input' => ['name' => 'src-1'], 'name' => 'B', 'description' => 'b', '_comment' => 'Shorter'],
    ]);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, '"_edited": [')
        && str_contains($prompt->prompt, 'The fields listed in `_edited` were set by the reviewer: keep their values unchanged.')
        && str_contains($prompt->prompt, 'Leave out `_comment`, `_input`, `_reason` and `_edited`.'));
});

it('says nothing about hand edits when no sent row has any', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c']]);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator()->refine($run, null);

    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, '_edited'));
});

it('ignores the AI\'s values for hand-edited fields', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'Acme Corp', 'description' => 'old'], 'edited_fields' => ['name'], 'draft_comment' => 'More detail'],
    ]);
    $a = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $a->id, 'name' => 'ACME', 'description' => 'new']], 'failed' => []]);

    refineGenerator()->refine($run, 'm');

    $a->refresh();

    expect($a->proposed)->toBe(['name' => 'Acme Corp', 'description' => 'new'])
        ->and($a->edited_fields)->toBe(['name'])
        ->and($a->comments[0]['changed'])->toBe(['description']);
});

it('counts a hand-edited required field as present when the AI leaves it out', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'Tom'], 'edited_fields' => ['name'], 'status' => StagedRecordStatus::Failed, 'reason' => 'no description', 'draft_comment' => 'Add one'],
    ]);
    $a = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $a->id, 'description' => 'A person']], 'failed' => []]);

    refineGenerator()->refine($run, null);

    expect($a->fresh()->status)->toBe(StagedRecordStatus::Ready)
        ->and($a->fresh()->proposed)->toBe(['name' => 'Tom', 'description' => 'A person']);
});

it('drops the metadata the AI returns for a hand-edited field', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'Acme Corp', 'description' => 'old'], 'edited_fields' => ['name'], 'draft_comment' => 'More detail'],
    ]);
    $a = refineRowAt($run, 0);

    StagedRowRefinement::apply(
        [$a],
        BatchResponse::fromArray(['records' => [['_row' => $a->id, 'name' => 'ACME', 'description' => 'new']], 'failed' => []]),
        1,
        null,
        now()->toIso8601String(),
        ['name', 'description'],
        metadata: [(string) $a->id => ['name' => ['evidence' => 'derived'], 'description' => ['evidence' => 'verbatim']]],
    );

    expect($a->fresh()->metadata)->toBe(['description' => ['evidence' => 'verbatim']])
        ->and($a->fresh()->proposed)->toBe(['name' => 'Acme Corp', 'description' => 'new']);
});

// ── Apply guidance to all rows (spec 64) ─────────────────────────

it('sends the given rows with the message as each row\'s comment, after its draft, and no separate message', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A', 'description' => 'a']],
        ['proposed' => ['name' => 'B', 'description' => 'b'], 'draft_comment' => 'Shorter'],
        ['proposed' => ['name' => 'C', 'description' => 'c'], 'draft_comment' => 'Not in the scope'],
    ]);
    [$a, $b, $c] = [refineRowAt($run, 0), refineRowAt($run, 1), refineRowAt($run, 2)];

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator()->refineAll($run, [$b->id, (string) $a->id], 'Write names as First Last.');

    AiGenerator::assertCalledTimes(1);
    AiGenerator::assertCalledWithRows(fn (array $rows): bool => $rows === [
        ['_row' => $a->id, '_input' => ['name' => 'src-0'], 'name' => 'A', 'description' => 'a', '_comment' => 'Write names as First Last.'],
        ['_row' => $b->id, '_input' => ['name' => 'src-1'], 'name' => 'B', 'description' => 'b', '_comment' => "Shorter\n\nWrite names as First Last."],
    ]);
    AiGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, '## Reviewer message')
        && substr_count($prompt->prompt, 'Write names as First Last.') === 2
        && ! str_contains($prompt->prompt, 'Not in the scope'));

    // A row outside the scope keeps its draft.
    expect($c->refresh()->draft_comment)->toBe('Not in the scope');
});

it('marks the history entry of every row sent to all rows, the draft moving into it', function () {
    $this->travelTo('2026-12-09 10:00:00');

    $run = refineStagedRun([
        ['proposed' => ['name' => 'A', 'description' => 'a']],
        ['proposed' => ['name' => 'B', 'description' => 'b'], 'draft_comment' => 'Shorter'],
    ]);
    [$a, $b] = [refineRowAt($run, 0), refineRowAt($run, 1)];

    AiGenerator::fake(['records' => [['_row' => $a->id, 'name' => 'A2', 'description' => 'a']], 'failed' => [['identifier' => (string) $b->id, 'reason' => 'cannot']]]);

    refineGenerator()->refineAll($run, [$a->id, $b->id], 'Be formal.');

    expect($a->refresh()->comments)->toBe([[
        'text' => 'Be formal.',
        'sent_at' => now()->toIso8601String(),
        'turn' => 1,
        'outcome' => 'updated',
        'scope' => 'all',
        'changed' => ['name'],
    ]])
        ->and($a->status)->toBe(StagedRecordStatus::Ready)
        ->and($b->refresh()->draft_comment)->toBeNull()
        ->and($b->status)->toBe(StagedRecordStatus::Failed)
        ->and($b->reason)->toBe('cannot')
        ->and($b->comments[0])->toMatchArray(['text' => "Shorter\n\nBe formal.", 'outcome' => 'failed', 'scope' => 'all'])
        ->and($run->fresh()->meta['staging']['turn'])->toBe(1);
});

it('leaves out excluded rows and rows of another run', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A']],
        ['proposed' => ['name' => 'B'], 'status' => StagedRecordStatus::Excluded],
    ]);
    $other = refineStagedRun([['proposed' => ['name' => 'Z']]]);
    [$a, $b, $z] = [refineRowAt($run, 0), refineRowAt($run, 1), refineRowAt($other, 0)];

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator()->refineAll($run, [$a->id, $b->id, $z->id, 'not-an-id'], 'm');

    AiGenerator::assertCalledWithRows(fn (array $rows): bool => array_column($rows, '_row') === [$a->id]);

    expect($b->refresh()->comments)->toBe([])
        ->and($z->refresh()->comments)->toBe([]);
});

it('keeps hand-edited fields when applying guidance to all rows', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'Acme Corp', 'description' => 'old'], 'edited_fields' => ['name']],
    ]);
    $a = refineRowAt($run, 0);

    AiGenerator::fake(['records' => [['_row' => $a->id, 'name' => 'ACME', 'description' => 'new']], 'failed' => []]);

    refineGenerator()->refineAll($run, [$a->id], 'More detail');

    AiGenerator::assertCalledWithRows(fn (array $rows): bool => $rows[0]['_edited'] === ['name']);

    expect($a->refresh()->proposed)->toBe(['name' => 'Acme Corp', 'description' => 'new']);
});

it('chunks the rows sent to all by the run\'s rows per call', function () {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A']],
        ['proposed' => ['name' => 'B']],
        ['proposed' => ['name' => 'C']],
    ]);

    $sent = [];
    EchoGeneratorFake::using(function (array $rows) use (&$sent): array {
        $sent[] = count($rows);

        return ['records' => [], 'failed' => []];
    });

    refineGenerator(perCall: 2)->refineAll($run, $run->stagedRecords()->pluck('id')->all(), 'm');

    expect($sent)->toBe([2, 1]);
});

it('refuses to apply guidance without a message or without rows', function (string $message, bool $withRows) {
    $run = refineStagedRun([
        ['proposed' => ['name' => 'A']],
        ['proposed' => ['name' => 'B'], 'status' => StagedRecordStatus::Excluded],
    ]);
    $ids = $withRows ? [refineRowAt($run, 0)->id] : [refineRowAt($run, 1)->id];

    AiGenerator::fake(['records' => [], 'failed' => []]);

    expect(fn () => refineGenerator()->refineAll($run, $ids, $message))
        ->toThrow(StagedRunException::class, 'Write a message to the AI, and show the rows to apply it to.');

    AiGenerator::assertNotCalled();
})->with([
    'blank message' => ['  ', true],
    'only excluded rows' => ['m', false],
]);

it('refuses to apply guidance to a run that is not staged', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A']]]);
    $run->update(['status' => BatchRunStatus::Completed]);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    expect(fn () => refineGenerator()->refineAll($run, [refineRowAt($run, 0)->id], 'm'))
        ->toThrow(StagedRunException::class, 'This run is not awaiting review (status: completed).');

    AiGenerator::assertNotCalled();
});

// ── The run's files (spec 69) ────────────────────────────────

/** A staged run with a commented row per name and one uploaded photo. */
function refineRunWithFile(int $rows = 1): SolarisBatchRun
{
    AiGenerator::fake(['records' => array_map(fn (int $i): array => ['_index' => $i, 'name' => 'A'], range(0, $rows - 1)), 'failed' => []]);

    $run = refineGenerator(rows: array_fill(0, $rows, ['name' => 'a']))
        ->attachments([(new Base64Image(base64_encode('the-photo'), 'image/png'))->as('page.png')])
        ->stageInline();

    AiGeneratorFake::reset();

    return commentAllRows($run);
}

function commentAllRows(SolarisBatchRun $run): SolarisBatchRun
{
    $run->stagedRecords()->get()->each(fn (SolarisStagedRecord $row) => $row->addDraftComment('again'));

    return $run->fresh();
}

/**
 * The number of files each of the `$calls` calls made since the fake was set up carried.
 *
 * @return array<int, int>
 */
function sentFileCounts(int $calls): array
{
    AiGenerator::assertCalledTimes($calls);

    $counts = [];
    AiGenerator::assertCalledWithAttachments(function (array $files) use (&$counts, $calls): bool {
        $counts[] = count($files);

        return count($counts) === $calls;
    });

    return $counts;
}

it('sends the files once per conversation', function () {
    signInRefineUser();
    $run = refineRunWithFile(3);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator(perCall: 1)->refine($run, null);
    refineGenerator(perCall: 1)->refine(commentAllRows($run), null);

    expect(sentFileCounts(6))->toBe([1, 0, 0, 0, 0, 0])
        ->and($run->fresh()->meta['staging']['calls_with_files'])->toBe(6);
});

it('sends them again once they drop out of the history', function (int $calls, int $sent, int $after) {
    signInRefineUser();
    $run = refineRunWithFile();

    AiGenerator::fake(['records' => [], 'failed' => []]);
    refineGenerator()->refine($run, null);

    $run = commentAllRows($run);
    $run->update(['meta' => [...$run->meta, 'staging' => [...$run->meta['staging'], 'calls_with_files' => $calls]]]);

    AiGenerator::fake(['records' => [], 'failed' => []]);
    refineGenerator()->refine($run->fresh(), null);

    expect(sentFileCounts(1))->toBe([$sent])
        ->and($run->fresh()->meta['staging']['calls_with_files'])->toBe($after);
})->with([
    'the message holding them is still in the history' => [25, 0, 26],
    'it has dropped out' => [26, 1, 1],
]);

it('sends them on every call without a user', function () {
    $run = refineStagedRun([['proposed' => ['name' => 'A'], 'draft_comment' => 'c1'], ['proposed' => ['name' => 'B'], 'draft_comment' => 'c2']]);

    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator(perCall: 1)
        ->attachments([new Base64Image(base64_encode('the-photo'), 'image/png')])
        ->refine($run, null);

    expect(sentFileCounts(2))->toBe([1, 1])
        ->and($run->fresh()->conversation_id)->toBeNull();
});

it('does not count a failed call', function () {
    signInRefineUser();
    $run = refineRunWithFile();

    AiGenerator::fakeEach([new RuntimeException('provider down'), ['records' => [], 'failed' => []]]);

    expect(fn () => refineGenerator()->refine($run, null))->toThrow(AiException::class, 'provider down');
    expect($run->fresh()->meta['staging'])->not->toHaveKey('calls_with_files');

    refineGenerator()->refine($run->fresh(), null);

    expect(sentFileCounts(2))->toBe([1, 1])
        ->and($run->fresh()->meta['staging']['calls_with_files'])->toBe(1);
});

it('sends the files in a conversation that has no counter yet, as one started on 0.5', function () {
    signInRefineUser();
    $run = refineRunWithFile();

    AiGenerator::fake(['records' => [], 'failed' => []]);
    refineGenerator()->refine($run, null);

    $run = commentAllRows($run);
    $staging = $run->meta['staging'];
    unset($staging['calls_with_files']);
    $run->update(['meta' => [...$run->meta, 'staging' => $staging]]);

    AiGenerator::fake(['records' => [], 'failed' => []]);
    refineGenerator()->refine($run->fresh(), null);

    expect($run->conversation_id)->toBeString()
        ->and(sentFileCounts(1))->toBe([1])
        ->and($run->fresh()->meta['staging']['calls_with_files'])->toBe(1);
});

it('does not send the files again after a turn that failed halfway', function () {
    signInRefineUser();
    $run = refineRunWithFile(3);

    AiGenerator::fakeEach([['records' => [], 'failed' => []], new RuntimeException('provider down')]);

    expect(fn () => refineGenerator(perCall: 1)->refine($run, null))->toThrow(AiException::class, 'provider down');
    expect($run->fresh()->meta['staging']['calls_with_files'])->toBe(1);

    AiGenerator::fake(['records' => [], 'failed' => []]);
    refineGenerator(perCall: 1)->refine(commentAllRows($run), null);

    expect(sentFileCounts(3))->toBe([0, 0, 0])
        ->and($run->fresh()->meta['staging']['calls_with_files'])->toBe(4);
});

it('sends the files again with a retried call', function () {
    signInRefineUser();
    $run = refineRunWithFile();

    AiGenerator::fakeEach([new RateLimitedException('slow down'), ['records' => [], 'failed' => []]]);

    refineGenerator()->refine($run, null, Inline::make()->retries(1, 0));

    expect(sentFileCounts(2))->toBe([1, 1])
        ->and($run->fresh()->meta['staging']['calls_with_files'])->toBe(1);
});

it('keeps the path of a file in the stored message, not its contents', function () {
    signInRefineUser();
    $run = refineRunWithFile();

    AiGenerator::fake(['records' => [], 'failed' => []]);
    refineGenerator()->refine($run, null);

    $stored = DB::table('agent_conversation_messages')->where('role', 'user')->value('attachments');

    expect($stored)->toContain('stored-image')
        ->toContain($run->id)
        ->not->toContain(base64_encode('the-photo'));
    AiGenerator::assertCalledWithAttachments(fn (array $files): bool => $files[0] instanceof StoredImage);
});

it('takes the files from the run, not from the generator, when its config can be read', function () {
    signInRefineUser();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A']], 'failed' => []]);
    $run = refineGenerator(rows: [['name' => 'a']])->stageInline();
    refineRowAt($run, 0)->addDraftComment('c');

    AiGeneratorFake::reset();
    AiGenerator::fake(['records' => [], 'failed' => []]);

    refineGenerator()
        ->attachments([new Base64Image(base64_encode('other'), 'image/png')])
        ->refine($run->fresh(), null);

    expect(sentFileCounts(1))->toBe([0]);
});
