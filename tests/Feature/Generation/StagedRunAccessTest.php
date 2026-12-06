<?php

use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AllowListStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\RecordingStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewHostComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

beforeEach(function () {
    Sleep::fake();
    AllowListStagedRunConfigurator::reset();
    ReviewHostComponent::$forRunOwner = false;
    ReviewHostComponent::$built = 0;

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

function accessUser(int $id): User
{
    $user = User::query()->find($id) ?? new User;
    $user->id = $id;
    $user->save();

    return $user;
}

function signInAccessUser(int $id): User
{
    $user = accessUser($id);
    test()->actingAs($user);

    return $user;
}

function accessGenerator(?string $configurator = null): AiGenerator
{
    $generator = AiGenerator::make()
        ->prompt('Describe the categories.')
        ->forModel(SeedCategory::class)
        ->only(['name', 'description'])
        ->inputRows(Rows::from([['name' => 'a'], ['name' => 'b']])->perCall(10))
        ->resultsTo(Create::records());

    return $configurator === null ? $generator : $generator->reviewUsing($configurator);
}

/** Stage two rows as user 1 (signed in afterwards), with the given configurator. */
function stageAccessRun(?string $configurator = AllowListStagedRunConfigurator::class): SolarisBatchRun
{
    signInAccessUser(1);

    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);

    $run = accessGenerator($configurator)->stageInline();

    AiGeneratorFake::reset();

    return $run->fresh();
}

function accessRowAt(SolarisBatchRun $run, int $position): SolarisStagedRecord
{
    return $run->stagedRecords()->where('position', $position)->firstOrFail();
}

/** Comment on row 0 and refine it to `$name` through the generator. */
function refineAccessRun(SolarisBatchRun $run, string $name, ?AiGenerator $generator = null): void
{
    $row = accessRowAt($run, 0);
    $row->addDraftComment('Change it');

    AiGenerator::fake(['records' => [['_row' => $row->id, 'name' => $name]], 'failed' => []]);

    ($generator ?? accessGenerator())->refine($run->fresh(), null);

    AiGeneratorFake::reset();
}

// ── Generator: a configurator decides ────────────────────────────

it('lets a colleague the configurator allows refine, approve and discard', function () {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = stageAccessRun();

    signInAccessUser(2);

    refineAccessRun($run, 'A2');
    expect(accessRowAt($run, 0)->proposed['name'])->toBe('A2');

    accessGenerator()->commit($run->fresh());
    expect($run->fresh()->status)->toBe(BatchRunStatus::Completed)
        ->and(SeedCategory::query()->pluck('name')->all())->toBe(['A2', 'B']);

    $other = stageAccessRun();
    signInAccessUser(2);

    accessGenerator()->discard($other);
    expect($other->fresh()->status)->toBe(BatchRunStatus::Discarded);
});

it('lets ->forUser() act as a colleague the configurator allows', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = stageAccessRun();
    auth()->logout();

    refineAccessRun($run, 'A2', accessGenerator()->forUser(accessUser(2)));

    expect(accessRowAt($run, 0)->proposed['name'])->toBe('A2');
});

it('refuses a user the configurator refuses, the stager included', function (int $actingId, string $operation) {
    AllowListStagedRunConfigurator::$allowed = ['3'];
    $run = stageAccessRun();
    accessRowAt($run, 0)->addDraftComment('c');

    signInAccessUser($actingId);
    AiGenerator::fake(['records' => [], 'failed' => []]);

    expect(fn () => match ($operation) {
        'refine' => accessGenerator()->refine($run->fresh(), null),
        'commit' => accessGenerator()->commit($run->fresh()),
        'discard' => accessGenerator()->discard($run->fresh()),
    })->toThrow(StagedRunException::class, 'This review belongs to another user.');

    AiGenerator::assertNotCalled();
    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged);
})->with([
    'a colleague' => [2],
    'the stager' => [1],
])->with(['refine', 'commit', 'discard']);

it('refuses a guest on a run with a configurator', function () {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = stageAccessRun();
    auth()->logout();

    expect(fn () => accessGenerator()->discard($run))->toThrow(StagedRunException::class);
});

it('keeps the stager-only rule without a configurator', function () {
    $run = stageAccessRun(configurator: null);

    expect($run->canReview(accessUser(1)))->toBeTrue()
        ->and($run->canReview(accessUser(2)))->toBeFalse()
        ->and($run->canReview(null))->toBeFalse();
});

it('lets a headless call without a user act on a run without a user, a configurator deciding for a signed-in user', function () {
    auth()->logout();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    $run = accessGenerator(AllowListStagedRunConfigurator::class)->stageInline();

    expect($run->user_id)->toBeNull()
        ->and($run->canReview(null))->toBeTrue()
        ->and($run->canReview(accessUser(2)))->toBeFalse();

    AllowListStagedRunConfigurator::$allowed = ['2'];
    expect($run->canReview(accessUser(2)))->toBeTrue();
});

// ── Conversation participant ─────────────────────────────────────

it('attributes a colleague\'s refine turns to them, in the run\'s one conversation', function () {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = stageAccessRun();

    refineAccessRun($run, 'A2');
    $conversationId = $run->fresh()->conversation_id;

    // A later turn gets later timestamps, so the message order below is the turn order.
    test()->travel(1)->minutes();
    signInAccessUser(2);
    refineAccessRun($run, 'A3');

    test()->travel(1)->minutes();
    signInAccessUser(1);
    refineAccessRun($run, 'A4');

    expect($run->fresh()->conversation_id)->toBe($conversationId)
        ->and(DB::table('agent_conversations')->count())->toBe(1)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->orderBy('created_at')->orderByRaw("case role when 'user' then 0 else 1 end")->get(['participant_id', 'role'])->map(fn ($m): string => $m->participant_id.':'.$m->role)->all())
        ->toBe(['1:user', '1:assistant', '2:user', '2:assistant', '1:user', '1:assistant']);
});

it('starts the run\'s conversation as the colleague who refines first', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = stageAccessRun();

    signInAccessUser(2);
    refineAccessRun($run, 'A2');

    $conversation = DB::table('agent_conversations')->where('id', $run->fresh()->conversation_id)->first();

    expect((int) $conversation->participant_id)->toBe(2);
});

// ── Tampering: the encrypted config decides ──────────────────────

it('refuses everyone when the meta configurator differs from the encrypted one', function (?string $stagedWith, ?string $metaSays) {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = stageAccessRun($stagedWith);

    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'configurator' => $metaSays]]]);
    $run = $run->fresh();

    expect($run->canReview(accessUser(2)))->toBeFalse()
        ->and($run->canReview(accessUser(1)))->toBeFalse();

    signInAccessUser(2);
    expect(fn () => accessGenerator()->discard($run))->toThrow(StagedRunException::class, 'This review belongs to another user.');
})->with([
    'a configurator added' => [null, AllowListStagedRunConfigurator::class],
    'the configurator removed' => [AllowListStagedRunConfigurator::class, null],
    'the configurator swapped' => [RecordingStagedRunConfigurator::class, AllowListStagedRunConfigurator::class],
]);

it('refuses everyone, the stager included, when a run staged with a configurator has a config that cannot be read', function (Closure $config) {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = stageAccessRun();

    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'config' => $config($run)]]]);
    $run = $run->fresh();

    expect(fn () => AiGenerator::stagedReviewConfigurator($run))->toThrow(InvalidArgumentException::class)
        ->and($run->canReview(accessUser(1)))->toBeFalse()
        ->and($run->canReview(accessUser(2)))->toBeFalse();
})->with([
    'removed' => [fn () => fn (SolarisBatchRun $run) => null],
    'not encrypted' => [fn () => fn (SolarisBatchRun $run) => 'garbage'],
    'encrypted with a rotated key' => [fn () => fn (SolarisBatchRun $run) => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encrypt(Crypt::decrypt($run->meta['review']['config']))],
    'not a staging config' => [fn () => fn (SolarisBatchRun $run) => Crypt::encrypt(['configurator' => AllowListStagedRunConfigurator::class])],
]);

it('keeps the stager-only rule when a run staged without a configurator has a config that cannot be read', function (?string $config) {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $run = stageAccessRun(configurator: null);

    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'config' => $config]]]);
    $run = $run->fresh();

    expect(AiGenerator::stagedReviewConfigurator($run))->toBeNull()
        ->and($run->canReview(accessUser(1)))->toBeTrue()
        ->and($run->canReview(accessUser(2)))->toBeFalse();
})->with(['removed' => [null], 'not encrypted' => ['garbage']]);

it('refuses a config copied from another run', function () {
    AllowListStagedRunConfigurator::$allowed = ['1', '2'];
    $permissive = stageAccessRun();
    $run = stageAccessRun(configurator: null);

    $run->update(['meta' => [...$run->meta, 'review' => $permissive->meta['review']]]);
    $run = $run->fresh();

    expect(fn () => AiGenerator::stagedReviewConfigurator($run))->toThrow(InvalidArgumentException::class)
        ->and($run->canReview(accessUser(2)))->toBeFalse()
        ->and($run->canReview(accessUser(1)))->toBeFalse()
        ->and(fn () => AiGenerator::fromStagedRun($run))->toThrow(InvalidArgumentException::class);
});

it('stores the run id in the encrypted config', function () {
    $run = stageAccessRun();

    expect(Crypt::decrypt($run->meta['review']['config'])->runId)->toBe($run->id);
});

it('reads the trusted configurator from the encrypted config', function () {
    $run = stageAccessRun();

    expect(AiGenerator::stagedReviewConfigurator($run))->toBe(AllowListStagedRunConfigurator::class)
        ->and(AiGenerator::stagedReviewConfigurator(stageAccessRun(configurator: null)))->toBeNull();
});

// ── Review UI ────────────────────────────────────────────────────

it('renders the review for a colleague the configurator allows', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = stageAccessRun();

    signInAccessUser(2);

    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])
        ->assertOk()
        ->assertCanSeeTableRecords($run->stagedRecords()->get());
});

it('forbids the review to a user the configurator refuses', function (?int $actingId) {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = stageAccessRun();

    auth()->logout();
    if ($actingId !== null) {
        signInAccessUser($actingId);
    }

    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertForbidden();
})->with(['another user' => [3], 'the stager' => [1], 'a guest' => [null]]);

it('forbids the review when the meta configurator was tampered with', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = stageAccessRun(configurator: null);
    $run->update(['meta' => [...$run->meta, 'review' => [...$run->meta['review'], 'configurator' => AllowListStagedRunConfigurator::class]]]);

    signInAccessUser(2);

    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertForbidden();
});

it('lets a configurator open a run without a user to the review UI, refine keeping a conversation under the reviewer', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    auth()->logout();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    $run = accessGenerator(AllowListStagedRunConfigurator::class)->stageInline();
    AiGeneratorFake::reset();

    expect($run->user_id)->toBeNull();

    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertForbidden();

    signInAccessUser(3);
    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertForbidden();

    signInAccessUser(2);
    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertOk();

    refineAccessRun($run, 'A2');

    $conversation = DB::table('agent_conversations')->where('id', $run->fresh()->conversation_id)->first();

    expect($conversation)->not->toBeNull()
        ->and((int) $conversation->participant_id)->toBe(2);
});

it('still refuses a run without a user in the review UI without a configurator', function () {
    auth()->logout();
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []]);
    $run = accessGenerator()->stageInline();

    signInAccessUser(2);

    Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->assertForbidden();
});

it('lets the host handle a colleague\'s operations, and refuses a refused user', function () {
    AllowListStagedRunConfigurator::$allowed = ['2'];
    $run = stageAccessRun();

    signInAccessUser(3);
    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null)
        ->assertNotified('This review belongs to another user.');
    expect($run->fresh()->status)->toBe(BatchRunStatus::Staged);

    signInAccessUser(2);
    Livewire::test(ReviewHostComponent::class, ['runId' => $run->id])
        ->dispatch(ReviewStagedRun::REQUESTED, runId: $run->id, operation: 'discard', message: null);
    expect($run->fresh()->status)->toBe(BatchRunStatus::Discarded);
});
