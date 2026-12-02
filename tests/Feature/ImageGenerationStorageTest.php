<?php

use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Image;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Tests\Fixtures\ImageGenerationFormComponent;

// Real pipeline (laravel/ai's own Image::fake()), not ImageGenerationActionFake.

it('stores the generated image on the per-action disk, directory and visibility', function () {
    Image::fake();
    Storage::fake('images');
    Storage::fake('local');

    $path = Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateWithStorage')
        ->assertHasNoActionErrors()
        ->get('data.featured_image');

    expect($path)->toStartWith('hero-images/');
    Storage::disk('images')->assertExists($path);
    Storage::disk('local')->assertMissing($path);
    expect(Storage::disk('images')->getVisibility($path))->toBe('public');
});

it('falls back to the configured disk, directory and visibility', function () {
    config()->set('filament-solaris.image_generation.default_disk', 'configured');
    config()->set('filament-solaris.image_generation.default_directory', 'configured-dir');
    config()->set('filament-solaris.image_generation.default_visibility', 'public');

    Image::fake();
    Storage::fake('configured');

    $path = Livewire::test(ImageGenerationFormComponent::class)
        ->callAction('generateImage')
        ->assertHasNoActionErrors()
        ->get('data.featured_image');

    expect($path)->toStartWith('configured-dir/');
    Storage::disk('configured')->assertExists($path);
    expect(Storage::disk('configured')->getVisibility($path))->toBe('public');
});
