<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Statikbe\FilamentSolaris\Support\Metadata\ClosureFieldMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\ConfidenceMetadata;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;

it('needs attention when the field would not start selected', function () {
    $evidence = EvidenceMetadata::make();
    $confidence = ConfidenceMetadata::make();

    expect($evidence->needsAttention(['evidence' => 'derived']))->toBeTrue()
        ->and($evidence->needsAttention(['evidence' => 'verbatim']))->toBeFalse()
        ->and($evidence->needsAttention([]))->toBeFalse()
        ->and($confidence->needsAttention(['confidence' => 0.2]))->toBeTrue()
        ->and($confidence->needsAttention(['confidence' => 0.95]))->toBeFalse()
        ->and((new ClosureFieldMetadata(fn (JsonSchemaTypeFactory $s): array => []))->needsAttention(['x' => 1]))->toBeFalse();
});
