<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Statikbe\FilamentSolaris\Enums\FailureReason;
use Throwable;

/**
 * Represents a single record the AI could not process (or that failed at write).
 * Identifier shape depends on the action mode:
 *   - updateRecords: the model's primary key value
 *   - createRecords + sourceRecords: the injected _index (int)
 *   - single-call createRecords (no source): freeform string (line number, CSV row, etc.)
 *   - silent drops / unmatched identifiers: null (or whatever the AI returned)
 *
 * $input carries the originating source row (array or Model) when it can be
 * recovered — whole-batch failures, silent drops, write errors, and AI-reported
 * failures whose identifier matches an input row. It is null for AI-reported
 * failures with no matching input (e.g. single-call createRecords parsing).
 *
 * $isError marks a reason built from a caught exception's message (a write,
 * AI call, attachments or job error): it may carry internals, so the review UI
 * shows a generic text for it (spec 60). An AI-reported reason (the model's
 * own `failed[]`) or a package-worded one is not an error.
 *
 * $kind is what the user is told about it (spec 71), $exception the class of a
 * failed AI call's exception.
 */
final readonly class FailedRecord
{
    public function __construct(
        public mixed $identifier,
        public string $reason,
        public mixed $input = null,
        public bool $isError = false,
        public FailureReason $kind = FailureReason::Other,
        public ?string $exception = null,
    ) {}

    /** A failed AI call: `$reason` is its message, as the developer sees it. */
    public static function fromAiError(mixed $identifier, string $reason, mixed $input, Throwable $e): self
    {
        return new self($identifier, $reason, $input, true, FailureReason::fromThrowable($e), FailureReason::causeOf($e));
    }
}
