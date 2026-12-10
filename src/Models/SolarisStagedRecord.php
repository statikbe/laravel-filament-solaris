<?php

namespace Statikbe\FilamentSolaris\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\Concerns\HasDisplayReason;
use Statikbe\FilamentSolaris\Support\Batch\StagedRowEditor;

/**
 * One generated row of a Staged run, waiting for review before it is written
 * (spec 59). The id doubles as the `_row` key the refine turn sends to the AI.
 * The review UI and the headless API both edit it through the helpers below.
 *
 * @property int $id
 * @property string $batch_run_id
 * @property int $position
 * @property ?array $source the input row as the prompt showed it (no model identity)
 * @property ?string $source_type a model row's morph class, set by the staging writer only
 * @property ?string $source_key a model row's key, set by the staging writer only
 * @property ?array $proposed
 * @property ?array<string, array<string, mixed>> $metadata per-field metadata (spec 61): field => keys; null without ->fieldMetadata() and on failed rows
 * @property ?array<int, string> $edited_fields the fields a reviewer set by hand (spec 63); null when none
 * @property array<int, array<string, mixed>> $edits hand edits (spec 63): user, edited at, field => [old, new]
 * @property StagedRecordStatus $status
 * @property ?string $reason
 * @property bool $is_error the reason is a caught exception's message ({@see HasDisplayReason})
 * @property ?string $draft_comment
 * @property array<int, array<string, mixed>> $comments history: sent comments (text, sent at, turn, outcome, changed fields) and hand edits (`kind` edit: editor, time, changes)
 * @property ?int $changed_in_turn
 */
class SolarisStagedRecord extends Model
{
    use HasDisplayReason;

    protected $fillable = [
        'batch_run_id',
        'position',
        'source',
        'source_type',
        'source_key',
        'proposed',
        'metadata',
        'edited_fields',
        'status',
        'reason',
        'is_error',
        'draft_comment',
        'comments',
        'edits',
        'changed_in_turn',
    ];

    /**
     * Every row edit bumps the run's updated_at — staged pruning keys on it.
     * Not `$touches = ['run']`: that loads the run through the relation on
     * every save, which an app forbidding lazy loading refuses. One update
     * query instead, skipped inside `Model::withoutTouchingOn([SolarisBatchRun::class])`.
     */
    protected static function booted(): void
    {
        static::saved(fn (self $row) => $row->touchRun());
        static::deleted(fn (self $row) => $row->touchRun());
    }

    /** Bump the run's updated_at with one query, without loading the run. */
    public function touchRun(): void
    {
        if (static::isIgnoringTouch(SolarisBatchRun::class) || $this->batch_run_id === null) {
            return;
        }

        $run = new SolarisBatchRun;

        SolarisBatchRun::query()
            ->whereKey($this->batch_run_id)
            ->toBase()
            ->update([$run->getUpdatedAtColumn() => $run->freshTimestampString()]);
    }

    protected $attributes = [
        'status' => 'ready',
        'comments' => '[]',
        'edits' => '[]',
        'is_error' => false,
    ];

    protected $casts = [
        'position' => 'integer',
        'source' => 'array',
        'proposed' => 'array',
        'metadata' => 'array',
        'edited_fields' => 'array',
        'status' => StagedRecordStatus::class,
        'comments' => 'array',
        'edits' => 'array',
        'changed_in_turn' => 'integer',
        'is_error' => 'boolean',
    ];

    public function getTable(): string
    {
        return FilamentSolaris::config()->getBatchStagedRecordsTable();
    }

    /**
     * The source model this row was staged from — [morph class, key] — or null
     * for an array or from-scratch row. Set by the staging writer only.
     *
     * @return array{0: string, 1: string}|null
     */
    public function sourceIdentity(): ?array
    {
        return $this->source_type === null || $this->source_key === null ? null : [$this->source_type, $this->source_key];
    }

    /** @return BelongsTo<SolarisBatchRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(SolarisBatchRun::class, 'batch_run_id');
    }

    /**
     * Add text to the draft comment — on a new line when a draft already exists,
     * so a bulk comment on many rows extends each row's own draft. Blank text is ignored.
     */
    public function addDraftComment(string $text): void
    {
        $text = trim($text);

        if ($text === '') {
            return;
        }

        $draft = $this->draft_comment;

        $this->update([
            'draft_comment' => $draft === null || $draft === '' ? $text : $draft."\n".$text,
        ]);
    }

    public function clearDraftComment(): void
    {
        $this->update(['draft_comment' => null]);
    }

    /** Constrain a query to rows with a draft comment. */
    public static function whereHasDraft(Builder $query): Builder
    {
        return $query->whereNotNull('draft_comment')->where('draft_comment', '!=', '');
    }

    /**
     * Constrain a query to rows with a draft comment or a comment sent in an
     * earlier turn. Hand edits (spec 63) share the history but are no comment:
     * a row with edits counts only with a history entry that is not one.
     */
    public static function whereCommented(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => static::whereHasDraft($q))
            ->orWhere(fn (Builder $q) => $q->whereJsonLength('comments', '>', 0));
    }

    /**
     * The row's history in time order: sent comments and hand edits (spec 63),
     * each edit tagged `kind: edit` for the view. Entries without a time keep
     * their place before the timed ones.
     *
     * @return list<array<string, mixed>>
     */
    public function history(): array
    {
        $entries = [
            ...array_map(fn (array $comment): array => [...$comment, '_at' => (string) ($comment['sent_at'] ?? '')], $this->comments ?? []),
            ...array_map(fn (array $edit): array => [...$edit, 'kind' => StagedRowEditor::HISTORY_KIND, '_at' => (string) ($edit['edited_at'] ?? '')], $this->edits ?? []),
        ];

        usort($entries, fn (array $a, array $b): int => strcmp($a['_at'], $b['_at']));

        return array_map(fn (array $entry): array => array_diff_key($entry, ['_at' => true]), $entries);
    }

    public function hasDraftComment(): bool
    {
        return $this->draft_comment !== null && $this->draft_comment !== '';
    }

    public function isExcluded(): bool
    {
        return $this->status === StagedRecordStatus::Excluded;
    }

    /** Leave the row out of refine turns and of the write on approve. */
    public function exclude(): void
    {
        if (! $this->isExcluded()) {
            $this->updateWhileStaged(['status' => StagedRecordStatus::Excluded]);
        }
    }

    /**
     * Bring an excluded row back. The pre-exclusion status is derived, not stored:
     * a failed row keeps its `reason` while excluded (and only failed rows have one),
     * so a reason restores `Failed`, no reason restores `Ready`.
     */
    public function include(): void
    {
        if ($this->isExcluded()) {
            $this->updateWhileStaged([
                'status' => $this->reason === null ? StagedRecordStatus::Ready : StagedRecordStatus::Failed,
            ]);
        }
    }

    /**
     * Constrain a query to rows whose run is still `Staged` — in the same
     * statement as an update, so an approve claimed in between (which fixes the
     * rows it writes) cannot be changed under it.
     */
    public static function whereRunStaged(Builder $query): Builder
    {
        return $query->whereHas('run', fn (Builder $run) => $run->where('status', BatchRunStatus::Staged));
    }

    /**
     * Update the row only while its run is still Staged (one conditional
     * statement); nothing changes once the run was approved or discarded.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateWhileStaged(array $attributes): bool
    {
        $this->fill($attributes);

        $updated = static::whereRunStaged(static::query()->whereKey($this->getKey()))
            ->update([...$this->getDirty(), $this->getUpdatedAtColumn() => $this->freshTimestampString()]);

        if ($updated === 0) {
            $this->refresh();

            return false;
        }

        $this->syncOriginal();
        $this->touchRun();

        return true;
    }
}
