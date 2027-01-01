<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;

/**
 * One chunk of a refine turn on a staged run (spec 59): the `## Records` entry
 * each commented row is sent as, and how the AI's batched answer is applied to
 * the rows.
 *
 * Applying, per sent row:
 * - returned in `records` → its schema fields (sanitized; any other key the AI
 *   adds is dropped, and so are the fields the reviewer set by hand, spec 63)
 *   are merged over `proposed`, the row is `ready` and its
 *   reason cleared; outcome `updated`. If the merged values still miss a
 *   required field (typically a failed row, which has no values yet, answered
 *   with a partial record), nothing is applied and the row is `failed` with
 *   reason `incomplete answer: missing …` instead — a ready row must be writable;
 *   with field metadata on (spec 61) the record's metadata replaces the row's;
 * - in `failed` → `failed` with the AI's reason, `proposed` kept; outcome `failed`;
 * - neither → left as it was; outcome `no_response`.
 *
 * A turn that applies a message to all rows (spec 64) sends each row the
 * message as its comment (after its draft, if any), and marks the history
 * entry `scope: all`.
 *
 * Either way the draft comment moves to the `comments` history — it was sent and
 * is part of the conversation, so leaving it as a draft would send it again on the
 * next turn — as `{text, sent_at, turn, outcome, changed[, reason]}`, `changed`
 * being the proposed fields whose value changed. `changed_in_turn` is set to the
 * turn when the row's values, status or reason changed.
 *
 * An answer for a row that was not sent in this chunk is ignored, as is a second
 * answer for the same row (the first wins, a record before a failure).
 *
 * @internal
 */
final class StagedRowRefinement
{
    public const UPDATED = 'updated';

    public const FAILED = 'failed';

    public const NO_RESPONSE = 'no_response';

    /** A history entry's `scope` when the comment was a message sent to all rows (spec 64). */
    public const SCOPE_ALL = 'all';

    /**
     * The comment a row is sent with: its draft, or — when the turn applies a
     * message to all rows (spec 64) — the message, after the draft when there is one.
     */
    public static function comment(SolarisStagedRecord $row, ?string $guidance = null): ?string
    {
        if ($guidance === null) {
            return $row->draft_comment;
        }

        return $row->hasDraftComment() ? $row->draft_comment."\n\n".$guidance : $guidance;
    }

    /**
     * The row as the refine turn sends it: its id, the input it was generated
     * from (narrowed to the prompt's context columns, as the staging prompt
     * showed it), its current proposed values, why it failed (a failed row),
     * the fields the reviewer set by hand (spec 63) and its comment
     * ({@see comment()}: the draft, and the message sent to all rows, if any).
     *
     * @return array<string, mixed>
     */
    public static function payload(SolarisStagedRecord $row, BatchPromptBuilder $context, ?string $guidance = null): array
    {
        $payload = [BatchPromptBuilder::ROW_KEY => $row->id];
        $input = $context->contextForRow($row->source ?? []);

        if ($input !== []) {
            $payload[BatchPromptBuilder::INPUT_KEY] = $input;
        }

        $payload = [...$payload, ...($row->proposed ?? [])];

        if ($row->status === StagedRecordStatus::Failed && $row->reason !== null) {
            $payload[BatchPromptBuilder::REASON_KEY] = $row->reason;
        }

        if (($row->edited_fields ?? []) !== []) {
            $payload[BatchPromptBuilder::EDITED_KEY] = array_values($row->edited_fields);
        }

        $payload[BatchPromptBuilder::COMMENT_KEY] = self::comment($row, $guidance);

        return $payload;
    }

    /**
     * @param  array<int|string, SolarisStagedRecord>  $rows  the chunk's rows, keyed by id
     * @param  array<int, string>  $columns  the response schema's fields; other returned keys are dropped
     * @param  array<int, string>  $required  the fields a ready row must have
     * @param  array<int|string, array<string, array<string, mixed>>>|null  $metadata  with field metadata on (spec 61): each returned record's metadata by row id, replacing an updated row's; null leaves it alone
     * @param  string|null  $guidance  the message sent to all rows (spec 64): part of each row's comment, its history entry marked `scope: all`
     * @param  bool  $nullIsNoAnswer  the AI had to answer every field: null for one the row has no value for is no answer, not a request to empty it
     * @return list<FailedRecord> the rows that failed
     */
    public static function apply(array $rows, BatchResponse $response, int $turn, ?SanitizerExecutor $sanitizers, string $sentAt, array $columns, array $required = [], ?array $metadata = null, ?string $guidance = null, bool $nullIsNoAnswer = false): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[(string) $row->id] = $row;
        }

        /** @var array<string, array{0: string, 1: array<string, mixed>|string}> $answers  id => [outcome, attrs|reason] */
        $answers = [];
        $failures = [];

        foreach ($response->records as $record) {
            $id = $record[BatchPromptBuilder::ROW_KEY] ?? null;

            if (is_scalar($id) && isset($byId[(string) $id]) && ! isset($answers[(string) $id])) {
                $row = $byId[(string) $id];
                // A field the reviewer set by hand (spec 63) keeps its value, whatever the AI returns for it.
                $fields = array_diff_key(array_intersect_key($record, array_flip($columns)), array_flip($row->edited_fields ?? []));

                if ($nullIsNoAnswer) {
                    $fields = array_filter($fields, fn (mixed $value, string $field): bool => $value !== null || isset($row->proposed[$field]), ARRAY_FILTER_USE_BOTH);
                }

                $answers[(string) $id] = self::answer($row, $fields, $required);

                if ($answers[(string) $id][0] === self::FAILED) {
                    $failures[] = new FailedRecord($id, (string) $answers[(string) $id][1], kind: FailureReason::Incomplete);
                }
            }
        }

        foreach ($response->failed as $failure) {
            $id = $failure->identifier;

            if ($id !== null && isset($byId[(string) $id]) && ! isset($answers[(string) $id])) {
                $answers[(string) $id] = [self::FAILED, $failure->reason];
                $failures[] = $failure;
            }
        }

        foreach ($byId as $id => $row) {
            [$outcome, $answer] = $answers[$id] ?? [self::NO_RESPONSE, null];

            if ($outcome === self::UPDATED && $metadata !== null) {
                $row->metadata = array_diff_key($metadata[$id] ?? [], array_flip($row->edited_fields ?? [])) ?: null;
            }

            self::applyTo($row, $outcome, $answer, $turn, $sanitizers, $sentAt, $guidance);
        }

        return $failures;
    }

    /**
     * A returned record as an outcome: `updated` with its fields, or `failed`
     * when the row would still miss a required field.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<int, string>  $required
     * @return array{0: string, 1: array<string, mixed>|string}
     */
    private static function answer(SolarisStagedRecord $row, array $fields, array $required): array
    {
        $missing = array_values(array_diff($required, array_keys([...($row->proposed ?? []), ...$fields])));

        return $missing === []
            ? [self::UPDATED, $fields]
            : [self::FAILED, 'incomplete answer: missing '.implode(', ', $missing)];
    }

    /**
     * @param  array<string, mixed>|string|null  $answer  the returned fields, the failure reason, or null
     */
    private static function applyTo(SolarisStagedRecord $row, string $outcome, array|string|null $answer, int $turn, ?SanitizerExecutor $sanitizers, string $sentAt, ?string $guidance): void
    {
        $before = $row->proposed ?? [];
        $entry = ['text' => self::comment($row, $guidance), 'sent_at' => $sentAt, 'turn' => $turn, 'outcome' => $outcome];

        if ($guidance !== null) {
            $entry['scope'] = self::SCOPE_ALL;
        }

        if ($outcome === self::UPDATED) {
            assert(is_array($answer));
            $proposed = [...$before, ...($sanitizers?->execute($answer) ?? $answer)];

            $row->proposed = $proposed;
            $row->status = StagedRecordStatus::Ready;
            $row->reason = null;
            $row->is_error = false;
            $entry['changed'] = self::changedFields($before, $proposed);
        } elseif ($outcome === self::FAILED) {
            assert(is_string($answer));
            $row->status = StagedRecordStatus::Failed;
            $row->reason = $answer;
            $row->is_error = false; // the AI's own reason (or a missing-field note), not an exception
            $entry['changed'] = [];
            $entry['reason'] = $answer;
        } else {
            $entry['changed'] = [];
        }

        if ($row->isDirty(['proposed', 'status', 'reason'])) {
            $row->changed_in_turn = $turn;
        }

        $row->comments = [...$row->comments, $entry];
        $row->draft_comment = null;
        $row->save();
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<int, string>
     */
    private static function changedFields(array $before, array $after): array
    {
        $changed = [];

        foreach (array_keys([...$before, ...$after]) as $field) {
            if (! array_key_exists($field, $before) || ! array_key_exists($field, $after) || $before[$field] !== $after[$field]) {
                $changed[] = (string) $field;
            }
        }

        return $changed;
    }
}
