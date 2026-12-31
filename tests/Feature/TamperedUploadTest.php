<?php

use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TagsInput;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Factories\FileUploadFactory;
use Statikbe\FilamentSolaris\Factories\TextFactory;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\ImageGenerationActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\SpatieTestModel;
use Statikbe\FilamentSolaris\Tests\Fixtures\TamperedUploadComponent;

/*
 * An upload field's state comes from the browser: a changed request can hold a
 * path instead of an upload. Solaris must not read that file for the AI, nor
 * show it in a review.
 */

const OTHERS_FILE = 'solaris-reviews/1/secret.pdf';

function resetTamperFakes(): void
{
    AiGenerateActionFake::reset();
    AiFormActionFake::reset();
    ImageGenerationActionFake::reset();
}

beforeEach(function () {
    resetTamperFakes();
    Storage::fake('local');
    Storage::disk('local')->put(OTHERS_FILE, '%PDF-1.4 secret');
    Storage::disk('local')->put('templates/preset.pdf', '%PDF-1.4 preset');

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    if (! Schema::hasTable('agent_conversations')) {
        (require dirname(__DIR__, 2).'/vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php')->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->text('description')->nullable();
        $table->timestamps();
    });

    $user = new User;
    $user->id = 1;
    $this->actingAs($user);

    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Acme', 'description' => 'A company']], 'failed' => []]]);
    AiFormAction::fake(['summary' => 'Test'])->fakeRefinement(['summary' => 'Refined']);
    ImageGenerationAction::fake();
});

afterEach(function () {
    resetTamperFakes();
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** Submit an action's modal with a field's state as a changed request would send it. */
function submitTampered(string $action, string $field, mixed $state): Testable
{
    return Livewire::test(TamperedUploadComponent::class)
        ->mountAction($action)
        ->set("mountedActions.0.data.{$field}", $state)
        ->callMountedAction();
}

/** The contents of the files the last text call got. */
function filesSentToAi(string $action): array
{
    $sent = [];
    $action::assertPrompted(function ($prompt) use (&$sent): bool {
        $sent = $prompt->attachments->map(fn ($file): string => $file->content())->all();

        return true;
    });

    return $sent;
}

dataset('tampered fields', [
    'single' => ['single', 'single', ['x' => OTHERS_FILE]],
    'multiple' => ['many', 'many', ['x' => OTHERS_FILE]],
    'not stored' => ['loose', 'loose', ['x' => OTHERS_FILE]],
    'multiple, not stored' => ['looseMany', 'looseMany', ['x' => OTHERS_FILE]],
    'in a section' => ['section', 'section', ['x' => OTHERS_FILE]],
    'in a section with a closure' => ['lazy', 'lazy', ['x' => OTHERS_FILE]],
    'in a section with its own schema' => ['ownSchema', 'ownSchema', ['x' => OTHERS_FILE]],
    'in a repeater' => ['pages', 'pages.a.scan', ['a' => ['scan' => ['x' => OTHERS_FILE]]]],
    'protection switched off' => ['optedOut', 'optedOut', ['x' => OTHERS_FILE]],
    'not an allowed path' => ['preset', 'preset', ['x' => OTHERS_FILE]],
]);

it('does not send or show a file of someone else', function () {
    submitTampered('generate', 'single', ['x' => OTHERS_FILE]);

    $run = SolarisBatchRun::query()->first();
    $review = $run === null ? '' : Livewire::test(ReviewStagedRun::class, ['runId' => $run->id])->html();

    expect($review)->not->toContain('secret.pdf');
    AiGenerateAction::assertNotCalled();
});

it('refuses a path in an upload field of a reviewed run', function (string $field, string $errorField, mixed $state) {
    submitTampered('generate', $field, $state)->assertHasErrors("mountedActions.0.data.{$errorField}");

    AiGenerateAction::assertNotCalled();
    expect(SolarisBatchRun::count())->toBe(0);
})->with('tampered fields');

it('refuses a path in an upload field of a form action', function (string $field, string $errorField, mixed $state) {
    submitTampered('fill', $field, $state)->assertHasErrors("mountedActions.0.data.{$errorField}");

    AiFormAction::assertNotCalled();
})->with('tampered fields');

it('refuses a path in an upload field of an image action', function (string $field, string $errorField, mixed $state) {
    submitTampered('image', $field, $state)->assertHasErrors("mountedActions.0.data.{$errorField}");

    ImageGenerationAction::assertNotCalled();
})->with('tampered fields');

it('refuses a path beside a real upload', function () {
    Livewire::test(TamperedUploadComponent::class)
        ->mountAction('generate')
        ->fillForm(['many' => [UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 mine')]])
        ->set('mountedActions.0.data.many.x', OTHERS_FILE)
        ->callMountedAction()
        ->assertHasErrors('mountedActions.0.data.many');

    AiGenerateAction::assertNotCalled();
});

it('still sends a real upload', function (string $field, bool $multiple) {
    $upload = UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 mine');

    Livewire::test(TamperedUploadComponent::class)
        ->callAction('generate', [$field => $multiple ? [$upload] : $upload])
        ->assertHasNoErrors();

    expect(filesSentToAi(AiGenerateAction::class))->toBe(['%PDF-1.4 mine'])
        ->and(SolarisBatchRun::count())->toBe(1);
})->with([
    'single' => ['single', false],
    'multiple' => ['many', true],
    'not stored' => ['loose', false],
    'multiple, not stored' => ['looseMany', true],
    'in a section' => ['section', false],
    'in a section with a closure' => ['lazy', false],
    'in a section with its own schema' => ['ownSchema', false],
    'protection switched off' => ['optedOut', false],
    'with allowed paths' => ['preset', false],
]);

it('still sends a real upload from a form and an image action', function () {
    foreach (['fill' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 mine'), 'image' => UploadedFile::fake()->image('a.png')] as $action => $upload) {
        Livewire::test(TamperedUploadComponent::class)->callAction($action, ['single' => $upload])->assertHasNoErrors();
    }

    expect(filesSentToAi(AiFormAction::class))->toBe(['%PDF-1.4 mine']);
    ImageGenerationAction::assertCalledWith(function ($prompt, $size, $quality, $provider, $model, $timeout, $disk, $directory, $attachments): void {
        expect($attachments)->toHaveCount(1);
    });
});

it('sends the stored uploads of a multiple field from a form action', function () {
    Livewire::test(TamperedUploadComponent::class)
        ->callAction('fill', ['many' => [
            UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 one'),
            UploadedFile::fake()->createWithContent('b.pdf', '%PDF-1.4 two'),
        ]])
        ->assertHasNoErrors();

    expect(filesSentToAi(AiFormAction::class))->toBe(['%PDF-1.4 one', '%PDF-1.4 two']);
});

it('sends a path the field allows', function () {
    submitTampered('generate', 'preset', ['x' => 'templates/preset.pdf'])->assertHasNoErrors();

    expect(filesSentToAi(AiGenerateAction::class))->toBe(['%PDF-1.4 preset']);
});

it('sends an upload and leaves out a path in the refinement chat', function () {
    Livewire::test(TamperedUploadComponent::class)
        ->callAction('chat')
        ->set('solarisRefinementAttachments', [
            'x' => OTHERS_FILE,
            'y' => createTempUploadedFile('a.pdf', 'application/pdf', '%PDF-1.4 mine'),
        ])
        ->call('solarisRefinePreview', 'Use this');

    AiFormActionFake::getInstance()->assertRefinedWith(function (string $message, array $attachments): void {
        expect($attachments)->toHaveCount(1)
            ->and($attachments[0]->content())->toBe('%PDF-1.4 mine');
    });
});

it('keeps the paths of a form field without protection', function () {
    Livewire::test(TamperedUploadComponent::class)
        ->set('data.open', ['x' => 'templates/preset.pdf'])
        ->callAction('readOpen');

    expect(filesSentToAi(AiFormAction::class))->toBe(['%PDF-1.4 preset']);
});

it('leaves out the paths a protected form field does not authorise', function (bool $hidden) {
    Livewire::test(TamperedUploadComponent::class)
        ->set('data.hide', $hidden)
        ->set('data.guarded', [
            'x' => OTHERS_FILE,
            'y' => 'templates/preset.pdf',
            'z' => createTempUploadedFile('a.pdf', 'application/pdf', '%PDF-1.4 mine'),
        ])
        ->callAction('readGuarded');

    expect(filesSentToAi(AiFormAction::class))->toBe(['%PDF-1.4 preset', '%PDF-1.4 mine']);
})->with(['visible' => [false], 'hidden by the request' => [true]]);

/** Run an action on a form field whose state holds an upload and two paths. */
function readTamperedField(string $action, string $field, bool $hide): array
{
    Livewire::test(TamperedUploadComponent::class)
        ->set('data.hide', $hide)
        ->set("data.{$field}", [
            'x' => OTHERS_FILE,
            'y' => 'templates/preset.pdf',
            'z' => createTempUploadedFile('a.pdf', 'application/pdf', '%PDF-1.4 mine'),
        ])
        ->callAction($action, arguments: ['field' => $field]);

    return filesSentToAi($action === 'readField' ? AiFormAction::class : AiGenerateAction::class);
}

it('lets the field that holds the state decide which paths are sent', function (string $action, string $field, bool $hide, array $sent) {
    expect(readTamperedField($action, $field, $hide))->toBe($sent);
})->with(['form action' => ['readField'], 'reviewed run' => ['reviewField']])->with([
    'removed by a closure' => ['removable', true, ['%PDF-1.4 mine']],
    'Media Library, removed by a closure' => ['removablePhoto', true, ['%PDF-1.4 mine']],
    'Media Library' => ['photo', false, ['%PDF-1.4 mine']],
    'Media Library, hidden' => ['photo', true, ['%PDF-1.4 mine']],
    'Media Library, nested' => ['nested.picture', false, ['%PDF-1.4 mine']],
    'nested, protected' => ['nested.scan', false, ['%PDF-1.4 preset', '%PDF-1.4 mine']],
    'nested, not protected' => ['nested.letter', false, ['%PDF-1.4 secret', '%PDF-1.4 preset', '%PDF-1.4 mine']],
    'not protected, namesake is' => ['scan', false, ['%PDF-1.4 secret', '%PDF-1.4 preset', '%PDF-1.4 mine']],
    'protected, namesake is not' => ['letter', false, ['%PDF-1.4 mine']],
    'two fields for the state, the last protected' => ['shared', false, ['%PDF-1.4 mine']],
    'two fields for the state, the first protected' => ['sharedReversed', false, ['%PDF-1.4 mine']],
    'Media Library after a hidden upload field' => ['sharedPhoto', false, ['%PDF-1.4 mine']],
    'Media Library before a hidden upload field' => ['sharedPhotoReversed', false, ['%PDF-1.4 mine']],
    'no field, only a nested namesake' => ['onlyNested', false, ['%PDF-1.4 mine']],
    'no field' => ['nowhere', false, ['%PDF-1.4 mine']],
    'a layout, not a field' => ['nested', false, ['%PDF-1.4 mine']],
]);

it('lets the field that is read decide for an action in a scope of its own', function (string $field, array $state, array $sent) {
    // A factory of the app that sends paths and reads them as Filament does, from the action's scope.
    $factory = new class(TagsInput::make('paths')) extends TextFactory
    {
        public static function toAttachments(mixed $value, ?string $disk): array
        {
            return FileUploadFactory::toAttachments($value, $disk);
        }
    };
    FilamentSolaris::registerFactory(TagsInput::class, $factory::class);

    Livewire::test(TamperedUploadComponent::class)
        ->set('data', array_replace_recursive(['nested' => ['paths' => []]], $state))
        ->callAction(TestAction::make('readFromNested')->schemaComponent('nested.paths')->arguments(['field' => $field]));

    expect(filesSentToAi(AiFormAction::class))->toBe($sent);
})->with([
    'upload field outside the scope, protected' => ['letter', ['letter' => [OTHERS_FILE]], []],
    'upload field outside the scope, not protected' => ['scan', ['scan' => [OTHERS_FILE]], ['%PDF-1.4 secret']],
    'upload field only in the scope' => ['onlyNested', ['onlyNested' => [OTHERS_FILE]], []],
    'custom field in the scope' => ['paths', ['nested' => ['paths' => ['templates/preset.pdf']], 'paths' => [OTHERS_FILE]], ['%PDF-1.4 preset']],
]);

it('ignores a bare path when no field holds the state', function () {
    Livewire::test(TamperedUploadComponent::class)
        ->set('data.nowhere', OTHERS_FILE)
        ->callAction('readField', arguments: ['field' => 'nowhere']);

    expect(filesSentToAi(AiFormAction::class))->toBe([]);
});

describe('Media Library uploads', function () {
    beforeEach(function () {
        if (! app()->getProvider(MediaLibraryServiceProvider::class)) {
            app()->register(MediaLibraryServiceProvider::class);
        }

        Storage::fake('public');
        createSpatieMediaLibraryTables();
        SpatieTestModel::query()->delete();
        $this->media = SpatieTestModel::create()
            ->addMedia(UploadedFile::fake()->image('photo.png'))
            ->toMediaCollection('default', 'public');
    });

    it('accepts the media of the record', function () {
        Livewire::test(TamperedUploadComponent::class)
            ->mountAction('media')
            ->set('mountedActions.0.data.photo', [$this->media->uuid => $this->media->uuid])
            ->callMountedAction()
            ->assertHasNoErrors();

        AiFormAction::assertCalled();
    });

    it('sends the media of a form field', function (string $field, bool $hide) {
        Livewire::test(TamperedUploadComponent::class)
            ->set('data.hide', $hide)
            ->set("data.{$field}", [$this->media->uuid => $this->media->uuid])
            ->callAction('readField', arguments: ['field' => $field]);

        expect(filesSentToAi(AiFormAction::class))->toBe([Storage::disk('public')->get($this->media->getPathRelativeToRoot())]);
    })->with(['visible' => ['photo', false], 'hidden' => ['photo', true], 'nested' => ['nested.picture', false]]);

    it('refuses a path', function (string $field) {
        submitTampered('media', $field, ['x' => OTHERS_FILE])->assertHasErrors("mountedActions.0.data.{$field}");

        AiFormAction::assertNotCalled();
    })->with(['photo', 'sent']);
});
