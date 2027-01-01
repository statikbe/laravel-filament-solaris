<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Statikbe\FilamentSolaris\Enums\FailureReason;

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
                fn (array $row): FailedRecord => self::failedByAi(
                    identifier: is_scalar($row['identifier'] ?? null) ? $row['identifier'] : null,
                    reason: is_scalar($row['reason'] ?? null) ? (string) $row['reason'] : '',
                ),
                self::objectList($payload, self::FAILED),
            ),
        );
    }

    /**
     * The answer of a call without source rows. Nothing shows which records are
     * missing there, so an answer that was cut off, or that has no `records` and
     * no `failed` at all, is unusable and throws: it must not pass for "nothing
     * found", which is an explicit empty `records`.
     *
     * @throws BatchGenerationException
     */
    public static function fromUnsourcedCall(StructuredAgentResponse $response): self
    {
        if ($response->steps->last()?->finishReason === FinishReason::Length) {
            throw self::malformed('the answer was cut off at the token limit');
        }

        $payload = $response->toArray();

        if (! isset($payload[self::RECORDS]) && blank($payload[self::FAILED] ?? null)) {
            throw self::malformed('the answer has no records');
        }

        return self::fromArray($payload);
    }

    private static function failedByAi(mixed $identifier, string $reason): FailedRecord
    {
        return new FailedRecord($identifier, $reason, kind: filled($reason) ? FailureReason::Message : FailureReason::Other);
    }

    /** An empty answer without failures: the input held no records. */
    public function isEmpty(): bool
    {
        return $this->records === [] && $this->failed === [];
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
        return BatchGenerationException::because('AI response error: '.$message, FailureReason::Incomplete);
    }
}
