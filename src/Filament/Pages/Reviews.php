<?php

namespace Statikbe\FilamentSolaris\Filament\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunTenant;
use Throwable;
use UnitEnum;

/**
 * The Reviews index (spec 60): the runs the signed-in user may review — runs
 * still preparing (`Staging`), awaiting review (`Staged`), and approved runs
 * still being written on the queue — each linking to its {@see ReviewRun} page.
 * Registered by {@see FilamentSolarisPlugin::reviews()}.
 *
 * Access is the run's policy ({@see SolarisBatchRun::ensureReviewer()}): the
 * candidates are the user's own runs and, separately, runs whose meta names a
 * configurator (a hint only), both in the current tenant by the tenant hint;
 * each candidate is then checked against the trusted, encrypted config
 * (configurator and tenant). Each of the two queries checks at most
 * {@see self::$candidateLimit} of the most recent runs per request; the page
 * says so when one is cut off.
 */
class Reviews extends Page implements HasTable
{
    use InteractsWithTable;

    /** The most recent candidates checked per request, for own runs and for configurator runs each; older ones are not listed. */
    public static int $candidateLimit = 500;

    protected static ?string $slug = 'solaris-reviews';

    protected string $view = 'filament-solaris::pages.reviews';

    /** @var Collection<int, SolarisBatchRun>|null per request */
    protected ?Collection $reviewableRuns = null;

    /** Whether a candidate query hit {@see self::$candidateLimit} this request. */
    protected bool $capped = false;

    /** @var array<string, string>|null user id => label, per request */
    protected ?array $userLabels = null;

    public static function canAccess(): bool
    {
        $plugin = FilamentSolarisPlugin::current();

        return $plugin !== null && $plugin->hasReviews() && $plugin->isVisible() && auth()->check();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (FilamentSolarisPlugin::current()?->isReviewsNavigationVisible() ?? false) && static::canAccess();
    }

    public static function getNavigationLabel(): string
    {
        return FilamentSolarisPlugin::current()?->getReviewsNavigationLabel() ?? (string) filament_solaris_trans('reviews.navigation_label');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return FilamentSolarisPlugin::current()?->getReviewsNavigationGroup();
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return SolarisIcon::NavigationReviews->resolve();
    }

    public static function getNavigationSort(): ?int
    {
        return FilamentSolarisPlugin::current()?->getReviewsNavigationSort();
    }

    public function getTitle(): string|Htmlable
    {
        return (string) filament_solaris_trans('reviews.title');
    }

    #[Unexposed]
    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => SolarisBatchRun::query()
                ->whereKey($this->reviewableRunIds())
                ->withCount([
                    'stagedRecords as ready_count' => fn (Builder $q) => $q->where('status', StagedRecordStatus::Ready),
                    'stagedRecords as failed_count' => fn (Builder $q) => $q->where('status', StagedRecordStatus::Failed),
                ]))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('action_name')
                    ->label((string) filament_solaris_trans('reviews.columns.action'))
                    ->formatStateUsing(fn (string $state): string => Str::headline($state)),
                TextColumn::make('user_id')
                    ->label((string) filament_solaris_trans('reviews.columns.started_by'))
                    ->state(fn (SolarisBatchRun $record): ?string => $this->userLabel($record))
                    ->placeholder('—'),
                TextColumn::make('started_at')
                    ->label((string) filament_solaris_trans('reviews.columns.staged_at'))
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable(),
                TextColumn::make('ready_count')
                    ->label((string) filament_solaris_trans('reviews.columns.ready'))
                    ->numeric(),
                TextColumn::make('failed_count')
                    ->label((string) filament_solaris_trans('reviews.columns.failed'))
                    ->numeric(),
                TextColumn::make('status')
                    ->label((string) filament_solaris_trans('reviews.columns.status'))
                    ->badge()
                    ->state(fn (SolarisBatchRun $record): string => static::stateOf($record))
                    ->formatStateUsing(fn (string $state): string => (string) filament_solaris_trans('reviews.state.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'staged' => 'warning',
                        'writing' => 'info',
                        default => 'gray',
                    }),
            ])
            ->recordUrl(fn (SolarisBatchRun $record): string => ReviewRun::getUrl(['run' => $record->getKey()]))
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            // Only while a run moves on by itself (preparing, writing): each poll re-checks every candidate.
            ->poll(fn (): ?string => $this->hasRunsInProgress() ? '10s' : null)
            ->emptyStateHeading((string) filament_solaris_trans('reviews.empty'));
    }

    /**
     * The ids of the runs listed.
     *
     * @return array<int, string>
     */
    #[Unexposed]
    public function reviewableRunIds(): array
    {
        return $this->reviewableRuns()->modelKeys();
    }

    /**
     * The runs listed: candidates (own runs, and runs with a configurator
     * hint, in a reviewable state and the current tenant), each checked with
     * the run's access policy for the signed-in user — once per request.
     *
     * @return Collection<int, SolarisBatchRun>
     */
    #[Unexposed]
    public function reviewableRuns(): Collection
    {
        if ($this->reviewableRuns !== null) {
            return $this->reviewableRuns;
        }

        $user = auth()->user();

        if ($user === null) {
            return $this->reviewableRuns = new Collection;
        }

        $userId = (string) $user->getAuthIdentifier();
        $limit = max(1, static::$candidateLimit);

        $own = static::candidates()->where('user_id', $userId)->limit($limit)->get();
        $shared = static::candidates()
            ->whereNotNull('meta->review->configurator')
            ->where(fn (Builder $q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $userId))
            ->limit($limit)
            ->get();

        $this->capped = $own->count() >= $limit || $shared->count() >= $limit;

        return $this->reviewableRuns = $own->concat($shared)
            ->filter(fn (SolarisBatchRun $run): bool => static::reviewable($run, $user))
            ->values();
    }

    /** Whether a candidate query was cut off at {@see self::$candidateLimit}: older runs are not listed. */
    #[Unexposed]
    public function isCapped(): bool
    {
        $this->reviewableRuns();

        return $this->capped;
    }

    /** Whether a listed run is still preparing or being written. */
    #[Unexposed]
    public function hasRunsInProgress(): bool
    {
        return $this->reviewableRuns()->contains(fn (SolarisBatchRun $run): bool => $run->status !== BatchRunStatus::Staged);
    }

    /**
     * Runs in a reviewable state in the current tenant (by the tenant hint),
     * newest first. A cheap pre-filter: the access decision is
     * {@see self::reviewable()}.
     *
     * @return Builder<SolarisBatchRun>
     */
    protected static function candidates(): Builder
    {
        $tenant = StagedRunTenant::current();

        return SolarisBatchRun::query()
            ->where(fn (Builder $q) => $q
                ->whereIn('status', [BatchRunStatus::Staging, BatchRunStatus::Staged])
                ->orWhere(fn (Builder $q) => $q
                    ->where('status', BatchRunStatus::Processing)
                    ->where('meta->staging->committing', true)))
            ->when(
                $tenant,
                fn (Builder $q, array $tenant) => $q
                    ->where('meta->review->tenant->type', $tenant['type'])
                    ->where('meta->review->tenant->key', $tenant['key']),
                fn (Builder $q) => $q->whereNull('meta->review->tenant'),
            )
            ->latest()
            ->orderByDesc('id');
    }

    /**
     * Whether the user may open the run's review page (tenant included), and
     * the page can rebuild its generator. A run whose access check throws (a
     * faulty configurator, a config that no longer resolves) is reported and
     * left out, so one bad run never breaks the index.
     */
    protected static function reviewable(SolarisBatchRun $run, Authenticatable $user): bool
    {
        if (! ReviewRun::canBeReviewedHere($run)) {
            return false;
        }

        try {
            $run->ensureReviewer($user);
        } catch (StagedRunException) {
            return false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    /** `preparing`, `staged` or `writing` — what the index and the page show. */
    public static function stateOf(SolarisBatchRun $run): string
    {
        return match ($run->status) {
            BatchRunStatus::Staging => 'preparing',
            BatchRunStatus::Staged => 'staged',
            BatchRunStatus::Processing => 'writing',
            default => $run->status->value,
        };
    }

    /**
     * The name (or e-mail, else id) of the user who started the run; the users
     * of all listed runs are loaded with one query.
     */
    #[Unexposed]
    public function userLabel(SolarisBatchRun $run): ?string
    {
        if ($run->user_id === null) {
            return null;
        }

        if ($this->userLabels === null) {
            $this->userLabels = [];
            $model = config('auth.providers.users.model');
            $ids = $this->reviewableRuns()->pluck('user_id')->filter()->unique()->values()->all();

            if ($ids !== [] && is_string($model) && is_subclass_of($model, Model::class)) {
                foreach ($model::query()->whereKey($ids)->get() as $user) {
                    $label = $user->getAttribute('name') ?? $user->getAttribute('email');
                    $this->userLabels[(string) $user->getKey()] = filled($label) ? (string) $label : (string) $user->getKey();
                }
            }
        }

        return $this->userLabels[$run->user_id] ?? $run->user_id;
    }
}
