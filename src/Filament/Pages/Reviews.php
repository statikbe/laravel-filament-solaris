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
use Illuminate\Support\Str;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\StagedRecordStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use UnitEnum;

/**
 * The Reviews index (spec 60): the runs the signed-in user may review — runs
 * still preparing (`Staging`), awaiting review (`Staged`), and approved runs
 * still being written on the queue — each linking to its {@see ReviewRun} page.
 * Registered by {@see FilamentSolarisPlugin::reviews()}.
 *
 * Access is the run's policy ({@see SolarisBatchRun::ensureReviewer()}): the
 * candidates are the user's own runs plus runs whose meta names a
 * configurator (a hint only), and each candidate is then checked against the
 * trusted, encrypted config. Only the {@see self::CANDIDATE_LIMIT} most recent
 * candidates are checked per request.
 */
class Reviews extends Page implements HasTable
{
    use InteractsWithTable;

    /** The most recent candidate runs checked per request; older ones are not listed. */
    public const CANDIDATE_LIMIT = 500;

    protected static ?string $slug = 'solaris-reviews';

    protected string $view = 'filament-solaris::pages.reviews';

    /** @var array<int, string>|null per request */
    protected ?array $reviewableRunIds = null;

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
        return FilamentSolarisPlugin::current()?->getReviewsNavigationIcon();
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
                    ->state(fn (SolarisBatchRun $record): ?string => static::userLabel($record))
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
            ->poll('15s')
            ->emptyStateHeading((string) filament_solaris_trans('reviews.empty'));
    }

    /**
     * The ids of the runs listed: candidates (own runs and runs with a
     * configurator hint, in a reviewable state), each checked with the run's
     * access policy for the signed-in user.
     *
     * @return array<int, string>
     */
    #[Unexposed]
    public function reviewableRunIds(): array
    {
        if ($this->reviewableRunIds !== null) {
            return $this->reviewableRunIds;
        }

        $user = auth()->user();

        if ($user === null) {
            return $this->reviewableRunIds = [];
        }

        return $this->reviewableRunIds = static::candidates($user)
            ->limit(self::CANDIDATE_LIMIT)
            ->get()
            ->filter(fn (SolarisBatchRun $run): bool => static::reviewable($run, $user))
            ->modelKeys();
    }

    /**
     * Runs in a reviewable state that are the user's own or name a
     * configurator — newest first. A cheap pre-filter: the access decision is
     * {@see self::reviewable()}.
     *
     * @return Builder<SolarisBatchRun>
     */
    protected static function candidates(Authenticatable $user): Builder
    {
        return SolarisBatchRun::query()
            ->where(fn (Builder $q) => $q
                ->whereIn('status', [BatchRunStatus::Staging, BatchRunStatus::Staged])
                ->orWhere(fn (Builder $q) => $q
                    ->where('status', BatchRunStatus::Processing)
                    ->where('meta->staging->committing', true)))
            ->where(fn (Builder $q) => $q
                ->where('user_id', (string) $user->getAuthIdentifier())
                ->orWhereNotNull('meta->review->configurator'))
            ->latest()
            ->orderByDesc('id');
    }

    /** Whether the user may open the run's review page, and the page can rebuild its generator. */
    protected static function reviewable(SolarisBatchRun $run, Authenticatable $user): bool
    {
        if (! ReviewRun::canBeReviewedHere($run)) {
            return false;
        }

        try {
            $run->ensureReviewer($user);
        } catch (StagedRunException) {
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

    /** The name (or e-mail, else id) of the user who started the run. */
    public static function userLabel(SolarisBatchRun $run): ?string
    {
        $user = $run->getUser();

        if ($user === null) {
            return $run->user_id;
        }

        $label = $user->getAttribute('name') ?? $user->getAttribute('email');

        return filled($label) ? (string) $label : $run->user_id;
    }
}
