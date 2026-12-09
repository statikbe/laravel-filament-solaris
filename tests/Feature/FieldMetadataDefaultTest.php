<?php

use Statikbe\FilamentSolaris\Actions\AiFormAction;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\ConfidenceMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;

it('defaults fieldMetadata() without an argument to evidence', function (string $action) {
    expect($action::make('a')->fieldMetadata()->getFieldMetadata())->toBeInstanceOf(EvidenceMetadata::class)
        ->and($action::make('b')->getFieldMetadata())->toBeNull()
        ->and($action::make('c')->fieldMetadata()->fieldMetadata(null)->getFieldMetadata())->toBeNull()
        ->and($action::make('d')->fieldMetadata(ConfidenceMetadata::make())->getFieldMetadata())->toBeInstanceOf(ConfidenceMetadata::class);
})->with(['AiFormAction' => [AiFormAction::class], 'AiGenerateAction' => [AiGenerateAction::class]]);

it('stores the badge closure on AiGenerateAction', function () {
    $badge = fn (): null => null;

    expect(AiGenerateAction::make('a')->fieldMetadataBadge($badge)->getFieldMetadataBadge())->toBe($badge)
        ->and(AiGenerateAction::make('b')->getFieldMetadataBadge())->toBeNull();
});
