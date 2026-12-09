<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\FieldEnvelopes;
use Statikbe\FilamentSolaris\Support\Metadata\Presets\EvidenceMetadata;

function envelopesFor(): FieldEnvelopes
{
    return FieldEnvelopes::for(EvidenceMetadata::make(), fn (JsonSchemaTypeFactory $s): array => [
        'name' => $s->string()->required(),
        'slug' => $s->string()->nullable(),
    ]);
}

it('reads the fields and the required ones from the unwrapped properties', function () {
    expect(envelopesFor()->fields)->toBe(['name', 'slug'])
        ->and(envelopesFor()->required)->toBe(['name']);
});

it('opens a record into values and metadata, leaving the identifier alone', function () {
    expect(envelopesFor()->open(['_index' => 3, 'name' => ['value' => 'A', 'evidence' => 'derived'], 'slug' => null]))->toBe([
        ['_index' => 3, 'name' => 'A', 'slug' => null],
        ['name' => ['evidence' => 'derived']],
        null,
    ]);
});

it('fails a record whose required field has no value', function () {
    [, , $reason] = envelopesFor()->open(['name' => ['evidence' => 'derived'], 'slug' => ['value' => 's', 'evidence' => 'verbatim']]);

    expect($reason)->toBe('incomplete answer: missing name');
});

it('moves incomplete records of a response to failed under their identifier', function () {
    [$response, $metadata] = envelopesFor()->openResponse(new BatchResponse(
        [['_row' => 1, 'name' => ['value' => 'A', 'evidence' => 'verbatim']], ['_row' => 2, 'name' => null]],
        [new FailedRecord(3, 'nope')],
    ), '_row');

    expect($response->records)->toBe([['_row' => 1, 'name' => 'A']])
        ->and(array_map(fn (FailedRecord $f): array => [$f->identifier, $f->reason], $response->failed))->toBe([[3, 'nope'], [2, 'incomplete answer: missing name']])
        ->and($metadata)->toBe(['1' => ['name' => ['evidence' => 'verbatim']]]);
});
