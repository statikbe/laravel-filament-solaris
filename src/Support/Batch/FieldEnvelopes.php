<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Support\Metadata\FieldMetadata;

/**
 * The per-field metadata envelopes of a generate run (spec 61): opens each
 * returned record into its plain values and its metadata before anything else
 * sees the row. Only the response schema's fields are unwrapped, so the row
 * identifier (`_index`, a primary key, `_row`) passes through.
 *
 * A required field without a value — a malformed envelope, or a null value —
 * makes the record incomplete: the row fails with
 * `incomplete answer: missing …`, as a refine turn's incomplete answer does.
 *
 * @internal
 */
final readonly class FieldEnvelopes
{
    /**
     * @param  array<int, string>  $fields  the response schema's fields (unwrapped)
     * @param  array<int, string>  $required  the fields a record must have a value for
     * @param  bool  $nullIsNoAnswer  leave out a field that isn't required when it has no value: the AI had to answer it, as a strict schema (spec 73) and every envelope ask
     */
    public function __construct(
        public FieldMetadata $metadata,
        public array $fields,
        public array $required,
        public bool $nullIsNoAnswer = false,
    ) {}

    /**
     * For a response schema's (unwrapped) property map.
     *
     * @param  Closure(JsonSchemaTypeFactory): array<string, Type>  $properties
     */
    public static function for(FieldMetadata $metadata, Closure $properties, bool $nullIsNoAnswer = false): self
    {
        $schema = new JsonSchemaTypeFactory;
        $map = $properties($schema);
        $required = $schema->object($map)->toArray()['required'] ?? [];

        return new self(
            $metadata,
            array_map('strval', array_keys($map)),
            array_values(array_map('strval', is_array($required) ? $required : [])),
            $nullIsNoAnswer,
        );
    }

    /**
     * The record's plain values and per-field metadata, or the reason it fails.
     *
     * @param  array<string, mixed>  $record
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: ?string} [values, metadata, failure reason]
     */
    public function open(array $record): array
    {
        $unwrapped = $this->metadata->unwrap($record, $this->fields);

        $missing = array_values(array_filter(
            $this->required,
            static fn (string $field): bool => ($unwrapped->values[$field] ?? null) === null,
        ));

        $values = $unwrapped->values;

        foreach ($this->nullIsNoAnswer ? $this->fields : [] as $field) {
            if (($values[$field] ?? null) === null) {
                unset($values[$field]);
            }
        }

        return [
            $values,
            $unwrapped->metadata,
            $missing === [] ? null : 'incomplete answer: missing '.implode(', ', $missing),
        ];
    }

    /**
     * A batched response with every record opened: an incomplete record moves
     * to `failed` under its identifier. Returns the opened response and each
     * returned record's metadata by identifier (the first record wins).
     *
     * @return array{0: BatchResponse, 1: array<int|string, array<string, array<string, mixed>>>}
     */
    public function openResponse(BatchResponse $response, string $identifierKey): array
    {
        $records = [];
        $metadata = [];
        $failed = $response->failed;

        foreach ($response->records as $record) {
            [$values, $fieldMetadata, $reason] = $this->open($record);

            if ($reason === null) {
                $records[] = $values;
                $id = $record[$identifierKey] ?? null;

                if (is_scalar($id) && ! isset($metadata[(string) $id])) {
                    $metadata[(string) $id] = $fieldMetadata;
                }

                continue;
            }

            $identifier = $record[$identifierKey] ?? null;
            $failed[] = new FailedRecord(is_scalar($identifier) ? $identifier : null, $reason, kind: FailureReason::Incomplete);
        }

        return [new BatchResponse($records, $failed), $metadata];
    }
}
