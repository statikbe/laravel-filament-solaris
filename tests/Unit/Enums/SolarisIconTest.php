<?php

use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;
use Statikbe\FilamentSolaris\FilamentSolarisServiceProvider;
use Statikbe\FilamentSolaris\Support\IconDefinition;

it('defines every case with exactly one IconDefinition and a description', function () {
    foreach (SolarisIcon::cases() as $case) {
        $attributes = (new ReflectionEnumBackedCase(SolarisIcon::class, $case->name))->getAttributes(IconDefinition::class);

        expect($attributes)->toHaveCount(1, "{$case->name} needs one #[IconDefinition]")
            ->and($case->description())->not->toBe('')
            ->and($case->default())->not->toBe('');
    }
});

it('uses unique dot-notation values with kebab-case segments', function () {
    $values = array_map(fn (SolarisIcon $case): string => $case->value, SolarisIcon::cases());

    expect($values)->toBe(array_values(array_unique($values)));

    foreach ($values as $value) {
        expect($value)->toMatch('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/');
    }
});

it('prefixes the alias with the solaris namespace', function () {
    expect(SolarisIcon::ActionAi->alias())->toBe('solaris::action.ai');
});

it('resolves to the default when nothing is registered', function () {
    expect(SolarisIcon::ActionAi->resolve())->toBe(Heroicon::OutlinedSparkles)
        ->and(SolarisIcon::ActionAi->isOverridden())->toBeFalse();
});

it('keeps the defaults of the formerly configurable icons', function () {
    expect(SolarisIcon::ActionAi->default())->toBe(Heroicon::OutlinedSparkles)
        ->and(SolarisIcon::ActionDictation->default())->toBe(Heroicon::OutlinedMicrophone)
        ->and(SolarisIcon::ActionImageGeneration->default())->toBe(Heroicon::OutlinedPhoto)
        ->and(SolarisIcon::ConversationSend->default())->toBe(Heroicon::OutlinedPaperAirplane)
        ->and(SolarisIcon::ConversationAttachment->default())->toBe(Heroicon::OutlinedPaperClip)
        ->and(SolarisIcon::NavigationReviews->default())->toBe(Heroicon::OutlinedClipboardDocumentCheck);
});

it('builds overrides from config, prefixing aliases and ignoring unknown keys', function () {
    config()->set('filament-solaris.icons', [
        'action.ai' => Heroicon::OutlinedBolt,
        'does.not-exist' => 'heroicon-o-star',
        'action' => 'heroicon-o-star', // a pre-0.5 key
    ]);

    expect(SolarisIcon::configOverrides())->toBe(['solaris::action.ai' => Heroicon::OutlinedBolt]);
});

it('lets a config override win over the default', function () {
    config()->set('filament-solaris.icons', ['navigation.reviews' => Heroicon::OutlinedFire]);

    FilamentIcon::register(SolarisIcon::configOverrides());

    expect(SolarisIcon::NavigationReviews->resolve())->toBe(Heroicon::OutlinedFire)
        ->and(SolarisIcon::NavigationReviews->isOverridden())->toBeTrue();
});

it('lets an app FilamentIcon registration win over config', function () {
    config()->set('filament-solaris.icons', ['navigation.reviews' => Heroicon::OutlinedFire]);

    FilamentIcon::register(SolarisIcon::configOverrides());
    FilamentIcon::register(['solaris::navigation.reviews' => 'heroicon-o-star']);

    expect(SolarisIcon::NavigationReviews->resolve())->toBe('heroicon-o-star');
});

it('registers config overrides as the package icons', function () {
    config()->set('filament-solaris.icons', ['review.tab.ready' => 'heroicon-o-star']);

    $getIcons = new ReflectionMethod(FilamentSolarisServiceProvider::class, 'getIcons');

    expect($getIcons->invoke(new FilamentSolarisServiceProvider(app())))
        ->toBe(['solaris::review.tab.ready' => 'heroicon-o-star']);
});

it('ships no icon overrides in the published config', function () {
    $config = require dirname(__DIR__, 3).'/config/filament-solaris.php';

    expect($config['icons'])->toBe([]);
});
