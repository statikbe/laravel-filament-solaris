<?php

namespace Statikbe\FilamentSolaris\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Events\SolarisBatchCompleted;
use Statikbe\FilamentSolaris\Events\SolarisBatchStarted;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunTenant;

/**
 * @property string $id
 * @property string $action_name
 * @property ?string $user_id
 * @property ?string $page
 * @property BatchRunStatus $status
 * @property ?int $total
 * @property int $succeeded
 * @property int $failed
 * @property int $discarded
 * @property ?array $meta
 * @property ?string $conversation_id laravel/ai conversation of a Staged run's refine turns (spec 59)
 */
class SolarisBatchRun extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $attributes = [
        'succeeded' => 0,
        'failed' => 0,
        'discarded' => 0,
    ];

    protected $casts = [
        'status' => BatchRunStatus::class,
        'total' => 'integer',
        'succeeded' => 'integer',
        'failed' => 'integer',
        'discarded' => 'integer',
        'meta' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /**
     * A run deleted on its own takes its review files along, once a surrounding
     * transaction commits. Pruning deletes in bulk and does it itself.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $run): void {
            $run->getConnection()->afterCommit(fn () => (new ReviewFiles)->delete($run));
        });
    }

    public function getTable(): string
    {
        return FilamentSolaris::config()->getBatchRunsTable();
    }

    /**
     * Open a Processing run and announce it via {@see SolarisBatchStarted}. The
     * single source of truth for run creation, shared by the inline (AiGenerator)
     * and queued (HasQueuedExecution) paths — each resolves the scalars itself
     * (total is null when the count is unknown until the model answers).
     * `collect_results` in meta tells FinalizeRun whether to read the run's
     * collected results (spec 56) — false leaves the results table untouched.
     *
     * @param  array<string, mixed>  $userInput
     * @param  array<int, class-string>  $completionHandlers
     * @param  class-string|null  $completionMessage  the CompletionMessage class the worker resolves (spec 56)
     * @param  array<string, mixed>  $runData  the app's own data (spec 70); only in meta when there is any
     */
    public static function start(
        string $actionName,
        ?string $userId,
        ?string $page,
        ?int $total,
        array $userInput,
        array $completionHandlers,
        bool $attachFailureReport,
        bool $collectResults,
        ?string $completionMessage,
        array $runData = [],
    ): self {
        $run = self::create([
            'action_name' => $actionName,
            'user_id' => $userId,
            'page' => $page,
            'status' => BatchRunStatus::Processing,
            'total' => $total,
            'meta' => [
                'userInput' => $userInput,
                'completionHandlers' => $completionHandlers,
                'attach_failure_report' => $attachFailureReport,
                'collect_results' => $collectResults,
                'completionMessage' => $completionMessage,
                ...($runData === [] ? [] : ['runData' => $runData]),
            ],
            'started_at' => now(),
        ]);

        SolarisBatchStarted::dispatch($run->id, $run->action_name, $run->user_id, $run->page, $run->total);

        return $run;
    }

    /** @return HasMany<SolarisBatchProblem, $this> */
    public function problems(): HasMany
    {
        return $this->hasMany(SolarisBatchProblem::class, 'batch_run_id');
    }

    /** @return HasMany<SolarisBatchResult, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(SolarisBatchResult::class, 'batch_run_id');
    }

    /** @return HasMany<SolarisStagedRecord, $this> */
    public function stagedRecords(): HasMany
    {
        return $this->hasMany(SolarisStagedRecord::class, 'batch_run_id');
    }

    /** A field's name as the review shows it: its `->fieldLabels()` label (spec 71), else the name as a heading. */
    public function fieldLabel(string $field): string
    {
        return $this->meta['staging']['labels'][$field] ?? Str::headline($field);
    }

    /**
     * Staged rows per status, rows with a comment (draft or sent), and rows
     * whose draft the next refine turn sends (excluded rows are not sent).
     *
     * @return array{ready: int, failed: int, excluded: int, commented: int, drafts: int}
     */
    public function stagedRowCounts(): array
    {
        $byStatus = $this->stagedRecords()->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'ready' => (int) ($byStatus[StagedRecordStatus::Ready->value] ?? 0),
            'failed' => (int) ($byStatus[StagedRecordStatus::Failed->value] ?? 0),
            'excluded' => (int) ($byStatus[StagedRecordStatus::Excluded->value] ?? 0),
            'commented' => $this->stagedRecords()->where(fn ($q) => SolarisStagedRecord::whereCommented($q))->count(),
            'drafts' => $this->stagedRecords()
                ->where('status', '!=', StagedRecordStatus::Excluded)
                ->where(fn ($q) => SolarisStagedRecord::whereHasDraft($q))
                ->count(),
        ];
    }

    /**
     * The first error of a run whose every staged row failed with an error — a
     * provider, network or credit problem rather than a judgement on the rows,
     * so there is nothing to review. Null when any row is ready, excluded or
     * failed on the AI's own judgement, or when nothing was staged.
     */
    public function stagedRunError(): ?string
    {
        $firstError = $this->stagedErrorRecords()
            ->orderBy('position')
            ->orderBy('id')
            ->value('reason');

        if ($firstError === null) {
            return null;
        }

        $hasOtherRow = $this->stagedRecords()
            ->where(fn ($q) => $q->where('status', '!=', StagedRecordStatus::Failed)->orWhere('is_error', false))
            ->exists();

        return $hasOtherRow ? null : (string) $firstError;
    }

    /**
     * How many staged rows failed with an error, and the first one's reason as
     * the review shows it above the table: as recorded to the user who started
     * the run (their failure report carries it too), as {@see SolarisStagedRecord::displayReason()}
     * to anyone else. Null when no row failed with an error.
     *
     * @return array{count: int, reason: string}|null
     */
    public function stagedErrorSummary(?Authenticatable $viewer): ?array
    {
        $first = $this->stagedErrorRecords()
            ->orderBy('position')
            ->orderBy('id')
            ->first();

        if ($first === null) {
            return null;
        }

        $isOwner = $this->user_id !== null
            && $viewer !== null
            && (string) $viewer->getAuthIdentifier() === $this->user_id;

        return [
            'count' => $this->stagedErrorRecords()->count(),
            'reason' => (string) ($isOwner ? $first->reason : $first->displayReason()),
        ];
    }

    /**
     * Staged rows that failed with an error rather than on the AI's judgement.
     *
     * @return HasMany<SolarisStagedRecord, $this>
     */
    private function stagedErrorRecords(): HasMany
    {
        return $this->stagedRecords()
            ->where('status', StagedRecordStatus::Failed)
            ->where('is_error', true);
    }

    /** @return HasMany<SolarisBatchProblem, $this> */
    public function failures(): HasMany
    {
        return $this->problems()->where('type', 'failure');
    }

    /** @return HasMany<SolarisBatchProblem, $this> */
    public function discards(): HasMany
    {
        return $this->problems()->where('type', 'discard');
    }

    /** Close the run; a reviewed one no longer needs its files ({@see releaseReviewFiles()}). */
    public function markCompleted(BatchRunStatus $status = BatchRunStatus::Completed): void
    {
        $this->update(['status' => $status, 'finished_at' => now()]);
        $this->releaseReviewFiles();
    }

    /**
     * Delete the uploads kept for the review (spec 69): the run's folder on the
     * review disk, and the files in its encrypted config. Never throws: a failure
     * is reported, and a folder that could not be deleted stays noted in `meta`
     * for pruning to try again. Does nothing for a run without a review.
     *
     * Waits for a surrounding transaction to commit: rolled back, the run is in
     * review again and still needs its files.
     */
    public function releaseReviewFiles(): void
    {
        if (isset($this->meta[ReviewFiles::META]) || isset($this->meta['review']['config'])) {
            $this->getConnection()->afterCommit(fn () => $this->releaseReviewFilesNow());
        }
    }

    /**
     * Works on the `meta` in the database rather than this instance's copy, so
     * it keeps what another process wrote there since this one was loaded.
     */
    private function releaseReviewFilesNow(): void
    {
        $deleted = (new ReviewFiles)->delete($this);

        rescue(fn () => $this->getConnection()->transaction(function () use ($deleted): void {
            $stored = static::query()->lockForUpdate()->find($this->getKey(), [$this->getKeyName(), 'meta']);

            if ($stored === null) {
                return;
            }

            $meta = $stored->meta ?? [];

            if ($deleted) {
                unset($meta[ReviewFiles::META]);
            }

            $this->meta = $meta;
            // A config that breaks in an unforeseen way must not keep the marker of a deleted folder.
            rescue(fn () => AiGenerator::dropStagedFiles($this));
            $this->save();
        }));
    }

    /**
     * Complete a staging run that has nothing to review: an empty source, or no
     * source rows and an answer without records (spec 68). No completion handlers
     * run, as nothing was approved. Returns whether it did.
     */
    public function completeWhenNothingFound(): bool
    {
        if ((int) $this->total > 0 || $this->stagedRecords()->exists()) {
            return false;
        }

        $this->total = 0;
        $this->markCompleted();

        SolarisBatchCompleted::dispatch($this->id, $this->action_name, 0, 0, 0, BatchRunStatus::Completed);

        return true;
    }

    /**
     * Save the run's changed attributes only if it is still `Staged` in the
     * database — one conditional update, so a review step (refine, approve,
     * discard) racing another one that already took the run out of review
     * saves nothing. Returns whether it saved.
     */
    public function saveWhileStaged(): bool
    {
        $saved = static::query()
            ->whereKey($this->getKey())
            ->where('status', BatchRunStatus::Staged)
            ->update([...$this->getDirty(), $this->getUpdatedAtColumn() => $this->freshTimestampString()]);

        if ($saved === 0) {
            return false;
        }

        $this->syncOriginal();

        return true;
    }

    /**
     * The review access policy (spec 59, spec 60): whether the user may review
     * this run — see it, refine, approve, discard.
     *
     * - A run staged with a configurator ({@see AiGenerator::reviewUsing()}):
     *   its `canReview()` decides entirely — a typical implementation includes
     *   the stager. The configurator comes from the run's encrypted config
     *   ({@see AiGenerator::stagedReviewConfigurator()}); a run whose meta names
     *   a configurator that cannot be trusted (config missing, unreadable, from
     *   another run, or a meta copy changed after staging) refuses everyone.
     * - Otherwise only the user it was staged for — the signed-in user, or the
     *   one a headless caller passes (`AiGenerator::forUser()`); users are
     *   compared by auth identifier, as `user_id` stores it.
     *
     * A run without a user (staged headless, nobody signed in) has no owner and
     * no conversation to protect: anyone may act on it without a configurator,
     * and with one a headless call without a user may (a signed-in user is
     * still asked). The review UI refuses such runs unless a configurator
     * decides ({@see self::ensureReviewer()}).
     */
    public function canReview(?Authenticatable $user): bool
    {
        try {
            $configurator = AiGenerator::stagedReviewConfigurator($this);
        } catch (InvalidArgumentException) {
            return false;
        }

        if ($configurator !== null) {
            return $user === null
                ? $this->user_id === null
                : app($configurator)->canReview($user, $this);
        }

        return $this->user_id === null
            || ($user !== null && (string) $user->getAuthIdentifier() === $this->user_id);
    }

    /**
     * Guard a review action on this run (spec 59: refine, commit, discard) with
     * the access policy, {@see self::canReview()}.
     *
     * @throws StagedRunException
     */
    public function ensureActingUser(?Authenticatable $user): void
    {
        if (! $this->canReview($user)) {
            throw StagedRunException::notOwner();
        }
    }

    /**
     * Guard the review UI (spec 59, spec 60): stricter than
     * {@see self::ensureActingUser()} — a signed-in user is required, and a run
     * without a user is refused unless a trusted configurator decides who may
     * review it — and the run must belong to the current Filament tenant
     * ({@see self::belongsToCurrentTenant()}). The headless API keeps the
     * lenient rule and has no tenant check.
     *
     * @throws StagedRunException
     */
    public function ensureReviewer(?Authenticatable $user): void
    {
        if (! $this->belongsToCurrentTenant()) {
            throw StagedRunException::otherTenant();
        }

        if ($this->user_id === null && ! $this->hasTrustedReviewConfigurator()) {
            throw StagedRunException::notReviewable();
        }

        if ($user === null) {
            throw StagedRunException::notOwner();
        }

        $this->ensureActingUser($user);
    }

    /**
     * Whether the run was staged in the current Filament tenant (spec 60): on a
     * panel with tenancy the trusted tenant ({@see AiGenerator::stagedReviewTenant()})
     * must be the current one; on a panel without tenancy the run must have
     * none. A tenant that cannot be trusted (hint and config differ) never matches.
     */
    public function belongsToCurrentTenant(): bool
    {
        try {
            return AiGenerator::stagedReviewTenant($this) === StagedRunTenant::current();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** Whether a configurator from the run's encrypted config decides who may review it. */
    protected function hasTrustedReviewConfigurator(): bool
    {
        try {
            return AiGenerator::stagedReviewConfigurator($this) !== null;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Resolve the user who triggered this run via the configured auth user model.
     * Not a relationship — the user model is config-driven, not a fixed FK. Returns
     * null when there is no user_id or the configured model isn't an Eloquent model.
     */
    public function getUser(): ?Model
    {
        return static::findUser($this->user_id);
    }

    /**
     * The user who approved this run on the queue (spec 60,
     * `meta.staging.approved_by`, recorded at the claim) — another user than
     * {@see self::getUser()} when a colleague approved it — resolved like it.
     */
    public function getApprover(): ?Model
    {
        $id = $this->meta['staging']['approved_by'] ?? null;

        return is_string($id) || is_int($id) ? static::findUser((string) $id) : null;
    }

    /**
     * The users to tell how the run ended: its user and, for a run approved on
     * the queue by someone else, its approver — each once. An ownerless run
     * goes to its approver alone.
     *
     * @return array<int, Model>
     */
    public function getNotifiables(): array
    {
        $users = array_filter([$this->getUser(), $this->getApprover()]);
        $unique = [];

        foreach ($users as $user) {
            $unique[$user::class.'|'.$user->getKey()] = $user;
        }

        return array_values($unique);
    }

    protected static function findUser(?string $id): ?Model
    {
        $userModel = config('auth.providers.users.model');

        if ($id === null || ! is_string($userModel) || ! is_subclass_of($userModel, Model::class)) {
            return null;
        }

        return $userModel::find($id);
    }
}
