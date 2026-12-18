<?php

use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\RichEditor\DictationRichEditorPlugin;

it('gives every Solaris action the default icon from SolarisIcon', function () {
    expect(AiFormAction::make('ai')->getIcon())->toBe(Heroicon::OutlinedSparkles)
        ->and(AiGenerateAction::make('gen')->getIcon())->toBe(Heroicon::OutlinedSparkles)
        ->and(ImageGenerationAction::make('img')->getIcon())->toBe(Heroicon::OutlinedPhoto)
        ->and(DictationFieldAction::make('dictate')->getIcon())->toBe(Heroicon::OutlinedMicrophone)
        ->and(DictationRichEditorPlugin::make()->getEditorTools()[0]->getIcon())->toBe(Heroicon::OutlinedMicrophone);
});

it('renders the overridden icon on the action buttons', function () {
    FilamentIcon::register([
        'solaris::action.ai' => Heroicon::OutlinedBolt,
        'solaris::action.image-generation' => 'heroicon-o-camera',
        'solaris::action.dictation' => 'heroicon-o-speaker-wave',
    ]);

    expect(AiFormAction::make('ai')->getIcon())->toBe(Heroicon::OutlinedBolt)
        ->and(AiGenerateAction::make('gen')->getIcon())->toBe(Heroicon::OutlinedBolt)
        ->and(ImageGenerationAction::make('img')->getIcon())->toBe('heroicon-o-camera')
        ->and(DictationFieldAction::make('dictate')->getIcon())->toBe('heroicon-o-speaker-wave')
        ->and(DictationRichEditorPlugin::make()->getEditorTools()[0]->getIcon())->toBe('heroicon-o-speaker-wave');
});

it('lets an icon set on the instance win over the SolarisIcon override', function () {
    FilamentIcon::register(['solaris::action.ai' => Heroicon::OutlinedBolt, 'solaris::action.dictation' => Heroicon::OutlinedBolt]);

    expect(AiFormAction::make('ai')->icon(Heroicon::OutlinedStar)->getIcon())->toBe(Heroicon::OutlinedStar)
        ->and(DictationRichEditorPlugin::make()->icon('heroicon-o-star')->getEditorTools()[0]->getIcon())->toBe('heroicon-o-star');
});

it('renders the overridden icons in the dictation modal', function () {
    FilamentIcon::register([
        'solaris::dictation.record' => new HtmlString('<svg data-test="record"></svg>'),
        'solaris::dictation.uploaded' => new HtmlString('<svg data-test="uploaded"></svg>'),
    ]);

    $html = view('filament-solaris::dictation-modal', ['statePath' => 'data.body'])->render();

    expect($html)->toContain('data-test="record"')->toContain('data-test="uploaded"');
});
