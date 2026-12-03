<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Prompts\ImagePrompt;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Events\SolarisResponseFailed;
use Statikbe\FilamentSolaris\Events\SolarisResponseReceived;
use Statikbe\FilamentSolaris\Testing\AiFormActionFake;
use Statikbe\FilamentSolaris\Testing\FakeRouter;
use Statikbe\FilamentSolaris\Testing\ImageGenerationActionFake;
use Statikbe\FilamentSolaris\Testing\WithImageGenerationActionFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AiFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ConversationalImageGenerationFormComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\ImageGenerationFormComponent;

uses(WithImageGenerationActionFake::class);

it('stores the faked image through the real storage path with the per-action disk, directory and visibility', function () {
    Storage::fake('images');
    Storage::fake('local');
    ImageGenerationAction::fake();

    $path = Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateWithStorage')
        ->assertHasNoActionErrors()
        ->get('data.featured_image');

    expect($path)->toStartWith('hero-images/')->toEndWith('.png');
    Storage::disk('images')->assertExists($path);
    Storage::disk('local')->assertMissing($path);
    expect(Storage::disk('images')->getVisibility($path))->toBe('public')
        ->and(Storage::disk('images')->get($path))->toStartWith("\x89PNG");

    ImageGenerationAction::assertCalledWith(function ($prompt, $size, $quality, $provider, $model, $timeout, $disk, $directory) {
        expect($disk)->toBe('images')
            ->and($directory)->toBe('hero-images');
    });
});

it('fires the real success event under the fake', function () {
    Storage::fake();
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    ImageGenerationAction::fake();

    Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateImage');

    Event::assertDispatchedTimes(SolarisResponseReceived::class, 1);
    Event::assertNotDispatched(SolarisResponseFailed::class);
});

it('asserts generated image prompts with assertGenerated', function () {
    Storage::fake('public');
    ImageGenerationAction::fake();

    Livewire::test(ImageGenerationFormComponent::class)
        ->fillForm(['title' => 'Red Shoes'])
        ->callAction('generateFullOptions');

    ImageGenerationAction::assertGenerated(fn (ImagePrompt $prompt): bool => $prompt->contains('Red Shoes')
        && $prompt->isLandscape()
        && $prompt->quality === 'high');

    expect(fn () => ImageGenerationAction::assertGenerated(fn (ImagePrompt $prompt): bool => $prompt->contains('Blue Hat')))
        ->toThrow(ExpectationFailedException::class);
});

it('scopes assertGenerated to the image action, next to another faked action', function () {
    Storage::fake();
    ImageGenerationAction::fake();
    AiFormAction::fake(['summary' => 'A summary']);

    Livewire::test(AiFormComponent::class)
        ->fillForm(['title' => 'Article', 'body' => 'Body of the article.'])
        ->callAction('generateSummary');

    Livewire::test(ImageGenerationFormComponent::class)
        ->fillForm(['title' => 'Red Shoes'])
        ->callAction('generateImage');

    expect(ImageGenerationActionFake::getInstance()->imagePrompts())->toHaveCount(1);
    ImageGenerationAction::assertCalledTimes(1);
    AiFormAction::assertCalledTimes(1);

    expect(fn () => ImageGenerationAction::assertGenerated(fn (ImagePrompt $prompt): bool => $prompt->contains('Body of the article.')))
        ->toThrow(ExpectationFailedException::class);
    expect(fn () => AiFormActionFake::getInstance()->assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Generate a product photo')))
        ->toThrow(ExpectationFailedException::class);
});

it('fails an un-faked image action call while another Solaris fake is active, without a real call', function () {
    Storage::fake();
    Event::fake([SolarisResponseReceived::class, SolarisResponseFailed::class]);
    AiFormAction::fake(['summary' => 'A summary']);

    Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateImage')
        ->assertNotified()
        ->assertFormSet(['featured_image' => null]);

    Event::assertNotDispatched(SolarisResponseReceived::class);
    Event::assertDispatched(SolarisResponseFailed::class, fn (SolarisResponseFailed $event): bool => str_contains(
        $event->exception->getMessage(),
        'No Solaris fake for '.ImageGenerationAction::class,
    ));
    expect(fn () => FakeRouter::reset())->toThrow(AssertionFailedError::class, 'No Solaris fake for '.ImageGenerationAction::class);
});

it('previews the faked image and stores it on accept', function () {
    Storage::fake();
    ImageGenerationAction::fake();

    $component = Livewire::test(ConversationalImageGenerationFormComponent::class)
        ->fillForm(['title' => 'Movie X'])
        ->callAction('generatePoster');

    expect($component->get('solarisPreviewData.imageMime'))->toBe('image/png')
        ->and(base64_decode($component->get('solarisPreviewData.imageBase64')))->toStartWith("\x89PNG");

    $component->call('solarisAcceptPreview');

    $path = $component->get('data.poster');
    expect($path)->toStartWith('ai-images/');
    Storage::disk()->assertExists($path);
});

it('answers a refinement turn through the fake and records it as a refinement', function () {
    Storage::fake();
    ImageGenerationAction::fake();

    Livewire::test(ConversationalImageGenerationFormComponent::class)
        ->fillForm(['title' => 'Movie X'])
        ->callAction('generatePoster')
        ->call('solarisRefinePreview', 'Make it warmer');

    ImageGenerationAction::assertCalledTimes(1);
    ImageGenerationActionFake::getInstance()->assertRefinedTimes(1);
    ImageGenerationActionFake::getInstance()->assertRefinedWith(function (string $message) {
        expect($message)->toBe('Make it warmer');
    });
    ImageGenerationAction::assertGenerated(fn (ImagePrompt $prompt): bool => $prompt->contains('Feedback: Make it warmer'));
});

// ──────────────────────────────────────────────────────────────
//  The fake never writes to a real disk
// ──────────────────────────────────────────────────────────────

it('fakes the action disk when the test did not, so nothing reaches the real disk', function () {
    $realRoot = config('filesystems.disks.'.config('filesystems.default').'.root');
    ImageGenerationAction::fake();

    $path = Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateImage')
        ->assertHasNoActionErrors()
        ->get('data.featured_image');

    Storage::disk()->assertExists($path);
    expect(Storage::disk()->path(''))->toStartWith(storage_path('framework/testing/disks/'))
        ->and(file_exists($realRoot.'/'.$path))->toBeFalse();
});

it('keeps a disk the test already faked, with its seeded files', function () {
    Storage::fake('public');
    Storage::disk('public')->put('seeded.txt', 'seed');
    ImageGenerationAction::fake();

    $path = Livewire::test(ImageGenerationFormComponent::class)
        ->fillForm(['title' => 'Red Shoes'])
        ->callAction('generateFullOptions')
        ->assertHasNoActionErrors()
        ->get('data.featured_image');

    Storage::disk('public')->assertExists('seeded.txt');
    Storage::disk('public')->assertExists($path);
});

it('fakes a disk the action resolves from a closure', function () {
    $realRoot = sys_get_temp_dir().'/solaris-other-disk-'.uniqid();
    config()->set('filesystems.disks.other', ['driver' => 'local', 'root' => $realRoot]);
    ImageGenerationAction::fake();

    $path = Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateOnClosureDisk')
        ->assertHasNoActionErrors()
        ->get('data.featured_image');

    Storage::disk('other')->assertExists($path);
    expect(Storage::disk('other')->path(''))->toStartWith(storage_path('framework/testing/disks/'))
        ->and(file_exists($realRoot.'/'.$path))->toBeFalse();
});

it('stages the faked image as an upload on a FileUpload target', function () {
    ImageGenerationAction::fake();

    $component = Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateIntoFileUpload')
        ->assertHasNoActionErrors();

    $files = $component->instance()->form->getRawState()['reference_image'] ?? null;

    expect($files)->toBeArray()->toHaveCount(1);

    $file = array_values($files)[0];
    expect($file)->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and($file->get())->toStartWith("\x89PNG");

    ImageGenerationAction::assertCalled();
});
