<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

/**
 * Parsed structured-output response from one batched AI call.
 * Universal payload shape for AiGenerateAction in forModel mode.
 */
final readonly class BatchResponse
{
    /** Top-level payload keys — the single source of truth for the batched shape. */
    public const RECORDS = 'records';

    public const FAILED = 'failed';

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<int, FailedRecord>  $failed
     */
    public function __construct(
        public array $records,
        public array $failed,
    ) {}

    /**
     * A payload without the batched shape (`records` or `failed` not a list of
     * objects) is an unusable AI response: it throws a BatchGenerationException,
     * so the processor fails the whole chunk as it does for a failed AI call
     * (not retried — the cause is not a provider failure). A missing or null
     * key counts as an empty list.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws BatchGenerationException
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            records: self::objectList($payload, self::RECORDS),
            failed: array_map(
                fn (array $row): FailedRecord => new FailedRecord(
                    identifier: is_scalar($row['identifier'] ?? null) ? $row['identifier'] : null,
                    reason: is_scalar($row['reason'] ?? null) ? (string) $row['reason'] : '',
                ),
                self::objectList($payload, self::FAILED),
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     *
     * @throws BatchGenerationException
     */
    private static function objectList(array $payload, string $key): array
    {
        $list = $payload[$key] ?? [];

        if (! is_array($list)) {
            throw self::malformed("expected `{$key}` to be a list of objects, got ".get_debug_type($list));
        }

        foreach ($list as $entry) {
            if (! is_array($entry)) {
                throw self::malformed("expected each `{$key}` entry to be an object, got ".get_debug_type($entry));
            }

            if ($entry !== [] && array_is_list($entry)) {
                throw self::malformed("expected each `{$key}` entry to be an object, got a JSON list");
            }
        }

        return array_values($list);
    }

    private static function malformed(string $message): BatchGenerationException
    {
        return new BatchGenerationException('AI response error: '.$message);
    }
}
