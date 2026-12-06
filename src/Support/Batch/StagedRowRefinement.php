<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;
use Statikbe\FilamentSolaris\Sanitizers\SanitizerExecutor;

/**
 * One chunk of a refine turn on a staged run (spec 59): the `## Records` entry
 * each commented row is sent as, and how the AI's batched answer is applied to
 * the rows.
 *
 * Applying, per sent row:
 * - returned in `records` → its fields (sanitized) are merged over `proposed`,
 *   the row is `ready` and its reason cleared; outcome `updated`;
 * - in `failed` → `failed` with the AI's reason, `proposed` kept; outcome `failed`;
 * - neither → left as it was; outcome `no_response`.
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

    /** Keys of a sent record that are not fields of the row. */
    private const SENT_ONLY_KEYS = [
        BatchPromptBuilder::ROW_KEY,
        BatchPromptBuilder::COMMENT_KEY,
        BatchPromptBuilder::INPUT_KEY,
        BatchPromptBuilder::REASON_KEY,
    ];

    /**
     * The row as the refine turn sends it: its id, the input it was generated
     * from, its current proposed values, why it failed (a failed row) and the
     * draft comment.
     *
     * @return array<string, mixed>
     */
    public static function payload(SolarisStagedRecord $row): array
    {
        $payload = [BatchPromptBuilder::ROW_KEY => $row->id];

        $input = self::input($row);

        if ($input !== null && $input !== []) {
            $payload[BatchPromptBuilder::INPUT_KEY] = $input;
        }

        $payload = [...$payload, ...($row->proposed ?? [])];

        if ($row->status === StagedRecordStatus::Failed && $row->reason !== null) {
            $payload[BatchPromptBuilder::REASON_KEY] = $row->reason;
        }

        $payload[BatchPromptBuilder::COMMENT_KEY] = $row->draft_comment;

        return $payload;
    }

    /**
     * The row's input as the prompt showed it, without the `_model` / `_key`
     * identity a model row carries; null on a from-scratch row.
     *
     * @return array<string, mixed>|null
     */
    public static function input(SolarisStagedRecord $row): ?array
    {
        if ($row->source === null) {
            return null;
        }

        return array_diff_key($row->source, array_flip(['_model', '_key']));
    }

    /**
     * @param  array<int|string, SolarisStagedRecord>  $rows  the chunk's rows, keyed by id
     */
    public static function apply(array $rows, BatchResponse $response, int $turn, ?SanitizerExecutor $sanitizers, string $sentAt): void
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[(string) $row->id] = $row;
        }

        /** @var array<string, array{0: string, 1: array<string, mixed>|string}> $answers  id => [outcome, attrs|reason] */
        $answers = [];

        foreach ($response->records as $record) {
            $id = $record[BatchPromptBuilder::ROW_KEY] ?? null;

            if (is_scalar($id) && isset($byId[(string) $id]) && ! isset($answers[(string) $id])) {
                $answers[(string) $id] = [self::UPDATED, array_diff_key($record, array_flip(self::SENT_ONLY_KEYS))];
            }
        }

        foreach ($response->failed as $failure) {
            $id = $failure->identifier;

            if ($id !== null && isset($byId[(string) $id]) && ! isset($answers[(string) $id])) {
                $answers[(string) $id] = [self::FAILED, $failure->reason];
            }
        }

        foreach ($byId as $id => $row) {
            [$outcome, $answer] = $answers[$id] ?? [self::NO_RESPONSE, null];

            self::applyTo($row, $outcome, $answer, $turn, $sanitizers, $sentAt);
        }
    }

    /**
     * @param  array<string, mixed>|string|null  $answer  the returned fields, the failure reason, or null
     */
    private static function applyTo(SolarisStagedRecord $row, string $outcome, array|string|null $answer, int $turn, ?SanitizerExecutor $sanitizers, string $sentAt): void
    {
        $before = $row->proposed ?? [];
        $entry = ['text' => $row->draft_comment, 'sent_at' => $sentAt, 'turn' => $turn, 'outcome' => $outcome];

        if ($outcome === self::UPDATED) {
            assert(is_array($answer));
            $proposed = [...$before, ...($sanitizers?->execute($answer) ?? $answer)];

            $row->proposed = $proposed;
            $row->status = StagedRecordStatus::Ready;
            $row->reason = null;
            $entry['changed'] = self::changedFields($before, $proposed);
        } elseif ($outcome === self::FAILED) {
            assert(is_string($answer));
            $row->status = StagedRecordStatus::Failed;
            $row->reason = $answer;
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
