<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Statikbe\FilamentSolaris\Support\ModelSchemaResolver;

/**
 * Wraps a model's resolved property map (from {@see ModelSchemaResolver}) in the
 * `records[]` + `failed[]` envelope the records-loop and single-call structured
 * responses share, including the synthetic identifier column the AI echoes back
 * (`_index` for positional matching, the model's primary key for updates, or
 * `_row` — the staged row id — for a refine turn).
 *
 * Filament-free: reused by the inline batch path, forModel single-call, and the
 * queued worker.
 */
class RecordsSchemaBuilder
{
    /**
     * @param  class-string  $modelClass
     * @param  array<string>  $only
     * @param  array<string>  $except
     * @param  array<string, string>  $hints
     * @param  array<string, array<int, mixed>>  $enums
     * @return array{records: Type, failed: Type}
     */
    public function build(
        JsonSchemaTypeFactory $schema,
        string $modelClass,
        string $identifierKey,
        array $only = [],
        array $except = [],
        array $hints = [],
        array $enums = [],
    ): array {
        $properties = (new ModelSchemaResolver)->resolve(
            $schema,
            $modelClass,
            $only,
            $except,
            $hints,
            $enums,
        );

        return $this->buildFromProperties($schema, $properties, $identifierKey);
    }

    /**
     * Wrap any per-record property map in the records[] + failed[] envelope.
     *
     * @param  array<string, Type>  $properties
     * @param  bool  $sourced  the call has input records; without them `records` is required, so an answer that lacks it is recognisably unusable ({@see BatchResponse::fromUnsourcedCall()})
     * @param  bool  $extracted  the call reads records from the input, so `_index` has no input record to echo
     * @return array{records: Type, failed: Type}
     */
    public function buildFromProperties(JsonSchemaTypeFactory $schema, array $properties, string $identifierKey, bool $sourced = true, bool $extracted = false): array
    {
        $properties[$identifierKey] = match ($identifierKey) {
            '_index' => $extracted
                ? $schema->integer()->description('Position of this record in `records`, starting at 0.')
                : $schema->integer()->description('The _index field from the input record. Echo unchanged.'),
            BatchPromptBuilder::ROW_KEY => $schema->integer()->description('The _row field from the input record. Echo unchanged.'),
            default => $schema->integer()->description('The primary key. Echo unchanged.'),
        };

        $records = $schema->array()->items($schema->object($properties));

        return [
            'records' => $sourced ? $records : $records->required(),
            'failed' => $schema->array()->items($schema->object([
                'identifier' => $schema->string()->description('Identifier of the failed input row (or freeform description in single-call mode).'),
                'reason' => $schema->string()->description('Short reason for the failure (max 200 chars).'),
            ])),
        ];
    }
}
