<?php

namespace Statikbe\FilamentSolaris\Livewire;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\BatchReportFormat;

/**
 * The problems of a closed review run (failed, discarded and hook-error rows),
 * as a table on the review page: numbered like the review table numbered the
 * rows, with the row's input, the kind and the reason, a modal with the full
 * reason and input, and — for the run's user — the failure report downloads.
 *
 * Reasons go through {@see SolarisBatchProblem::displayReason()} (exception
 * messages generic unless `app.debug`), and the search never matches a hidden
 * one. Access is the review page's: the run's review policy, checked on every request.
 */
class ReviewRunProblems extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;
    use WithoutUrlPagination;

    /** Inputs longer than this are truncated in the table, the full input in a tooltip. */
    public const TRUNCATE_AT = 80;

    /** The kinds of problem: icon (resolved by {@see tabs()}) and badge colour. */
    public const KINDS = [
        'failure' => ['icon' => SolarisIcon::ProblemsKindFailure, 'color' => 'danger'],
        'discard' => ['icon' => SolarisIcon::ProblemsKindDiscard, 'color' => 'gray'],
        'hook_error' => ['icon' => SolarisIcon::ProblemsKindHookError, 'color' => 'warning'],
    ];

    #[Locked]
    public string $runId;

    /** The user the component was opened for: another signed-in user is refused. */
    #[Locked]
    public string $reviewerId;

    /** The kind tab: all, or one of {@see KINDS}. */
    public string $activeTab = 'all';

    protected ?SolarisBatchRun $loadedRun = null;

    /** @var list<string>|null */
    protected ?array $loadedInputKeys = null;

    public function mount(string $runId): void
    {
        $this->runId = $runId;
        $this->reviewerId = (string) auth()->id();

        $this->authorizeRun();
    }

    public function hydrate(): void
    {
        $this->authorizeRun();
    }

    #[Unexposed]
    public function run(): SolarisBatchRun
    {
        return $this->loadedRun ??= SolarisBatchRun::query()->findOrFail($this->runId);
    }

    /**
     * The kind tabs with their count, only when the run has more than one
     * kind of problem; otherwise none.
     *
     * @return array<string, array{icon: string|BackedEnum|Htmlable, color: string, count: int}>
     */
    #[Unexposed]
    public function tabs(): array
    {
        $counts = $this->run()->problems()->toBase()
            ->selectRaw('type, count(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        if (count($counts) < 2) {
            return [];
        }

        $tabs = ['all' => ['icon' => SolarisIcon::ProblemsTabAll->resolve(), 'color' => 'gray', 'count' => array_sum($counts)]];

        foreach (self::KINDS as $kind => $tab) {
            if (isset($counts[$kind])) {
                $tabs[$kind] = [...$tab, 'icon' => $tab['icon']->resolve(), 'count' => $counts[$kind]];
            }
        }

        return $tabs;
    }

    public function updatedActiveTab(): void
    {
        $this->resetPage();
    }

    #[Unexposed]
    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->problemsOnTab())
            ->heading((string) filament_solaris_trans('reviews.page.problems_heading'))
            // Row order, numerically (identifiers are strings); row-less problems last.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw('case when identifier is null then 1 else 0 end')
                ->orderByRaw('length(identifier)')
                ->orderBy('identifier')
                ->orderBy('id'))
            ->columns([
                TextColumn::make('identifier')
                    ->label(fn (): string => (string) filament_solaris_trans('reviews.problems.columns.'.$this->identifierLabel()))
                    ->state(fn (SolarisBatchProblem $record): string => $this->displayIdentifier($record))
                    ->fontFamily('mono')
                    ->color('gray'),
                TextColumn::make('type')
                    ->label((string) filament_solaris_trans('reviews.problems.columns.type'))
                    ->badge()
                    ->state(fn (SolarisBatchProblem $record): string => $this->kindLabel($record->type))
                    ->color(fn (SolarisBatchProblem $record): string => self::KINDS[$record->type]['color'] ?? 'gray')
                    ->icon(fn (SolarisBatchProblem $record): string|BackedEnum|Htmlable|null => $record->is_error ? SolarisIcon::ProblemsError->resolve() : null)
                    ->tooltip(fn (SolarisBatchProblem $record): ?string => $record->is_error ? (string) filament_solaris_trans('reviews.problems.error_tooltip') : null),
                TextColumn::make('input')
                    ->label((string) filament_solaris_trans('reviews.problems.columns.input'))
                    ->state(fn (SolarisBatchProblem $record): string => self::summarizeInput($record->input))
                    ->limit(self::TRUNCATE_AT)
                    ->tooltip(fn (SolarisBatchProblem $record): ?string => mb_strlen(self::summarizeInput($record->input)) > self::TRUNCATE_AT ? self::summarizeInput($record->input) : null),
                TextColumn::make('reason')
                    ->label((string) filament_solaris_trans('reviews.problems.columns.reason'))
                    ->state(fn (SolarisBatchProblem $record): string => (string) $record->displayReason())
                    ->wrap()
                    ->lineClamp(2)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $this->whereMatches($query, $search)),
            ])
            ->searchPlaceholder((string) filament_solaris_trans('reviews.problems.search_placeholder'))
            ->recordAction('view')
            ->recordActions([$this->viewAction()])
            ->headerActions($this->reportActions())
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    #[Unexposed]
    public function render(): View
    {
        return view('filament-solaris::review.problems');
    }

    /** The input as a short line: its non-empty scalar values, internal keys (`_…`) left out. */
    public static function summarizeInput(?array $input): string
    {
        $values = [];

        foreach ($input ?? [] as $key => $value) {
            if (str_starts_with((string) $key, '_') || $value === null || $value === '') {
                continue;
            }

            $values[] = ReviewStagedRun::displayValue($value);
        }

        return $values === [] ? '—' : implode(' · ', $values);
    }

    /**
     * The problem's number as the reviewer knows it: a row position counted
     * from 1, like the review table; an Update's record key as is; a run
     * staged before identifiers were recorded shows the raw identifier.
     */
    #[Unexposed]
    public function displayIdentifier(SolarisBatchProblem $problem): string
    {
        $identifier = $problem->identifier;

        if ($identifier === null || $identifier === '') {
            return '—';
        }

        return $this->identifiedBy() === AiGenerator::IDENTIFIED_BY_POSITION && ctype_digit($identifier)
            ? (string) ((int) $identifier + 1)
            : $identifier;
    }

    protected function identifiedBy(): ?string
    {
        $identifiedBy = $this->run()->meta['staging']['identified_by'] ?? null;

        return is_string($identifiedBy) ? $identifiedBy : null;
    }

    /** row / record / identifier: the identifier column's label key. */
    protected function identifierLabel(): string
    {
        return match ($this->identifiedBy()) {
            AiGenerator::IDENTIFIED_BY_POSITION => 'row',
            AiGenerator::IDENTIFIED_BY_KEY => 'record',
            default => 'identifier',
        };
    }

    protected function kindLabel(string $type): string
    {
        return isset(self::KINDS[$type]) ? (string) filament_solaris_trans('reviews.problems.types.'.$type) : $type;
    }

    protected function problemsOnTab(): Builder
    {
        $query = SolarisBatchProblem::query()->where('batch_run_id', $this->runId);

        return isset(self::KINDS[$this->activeTab]) ? $query->where('type', $this->activeTab) : $query;
    }

    /**
     * Search the input's values and the reasons the viewer sees: an exception
     * message shown as a generic text is not searched, or a search could tell
     * what it says.
     */
    protected function whereMatches(Builder $query, string $search): Builder
    {
        // `!` escapes the LIKE wildcards: unlike a backslash it needs no escaping
        // in the SQL string literal on any database.
        $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
        $grammar = $query->getQuery()->getGrammar();

        return $query->where(function (Builder $query) use ($term, $grammar): void {
            $query->where(function (Builder $query) use ($term): void {
                $query->whereRaw("lower(reason) like ? escape '!'", [$term]);

                if (! config('app.debug')) {
                    $query->where('is_error', false);
                }
            });

            foreach ($this->inputKeys() as $key) {
                $path = $grammar->wrap($query->qualifyColumn('input').'->'.$key);
                $query->orWhereRaw("lower({$path}) like ? escape '!'", [$term]);
            }
        });
    }

    /**
     * The keys of the run's problem inputs, to search each value through the
     * database's JSON path (compared unescaped, on every database).
     *
     * @return list<string>
     */
    protected function inputKeys(): array
    {
        if ($this->loadedInputKeys !== null) {
            return $this->loadedInputKeys;
        }

        $keys = [];

        $this->run()->problems()->whereNotNull('input')->select(['id', 'input'])->lazyById(500)
            ->each(function (SolarisBatchProblem $problem) use (&$keys): void {
                foreach (array_keys($problem->input ?? []) as $key) {
                    $key = (string) $key;

                    // Only plain keys make a JSON path; anything else is not searched.
                    if (preg_match('/^[A-Za-z0-9_]+$/', $key) === 1 && ! str_starts_with($key, '_')) {
                        $keys[$key] = true;
                    }
                }
            });

        return $this->loadedInputKeys = array_keys($keys);
    }

    protected function viewAction(): Action
    {
        return Action::make('view')
            ->label((string) filament_solaris_trans('review.actions.open'))
            ->icon(SolarisIcon::ReviewRowOpen->resolve())
            ->iconButton()
            ->modalHeading(fn (SolarisBatchProblem $record): string => (string) filament_solaris_trans(
                'reviews.problems.heading.'.$this->identifierLabel(),
                ['identifier' => $this->displayIdentifier($record)],
            ))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalContent(fn (SolarisBatchProblem $record): View => view('filament-solaris::review.problem', [
                'problem' => $record,
                'run' => $this->run(),
                'kind' => $this->kindLabel($record->type),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel((string) filament_solaris_trans('reviews.problems.close'));
    }

    /**
     * The failure report downloads, for the run's user only: the report keeps
     * every reason as recorded (exception messages included), so colleagues
     * reviewing the run get the generic reasons, not the report.
     *
     * @return list<Action>
     */
    protected function reportActions(): array
    {
        $run = $this->run();

        if ($run->user_id === null || $this->reviewerId !== $run->user_id) {
            return [];
        }

        return array_map(
            fn (BatchReportFormat $format): Action => Action::make('download_'.$format->value)
                ->label((string) filament_solaris_trans('reviews.page.download_'.$format->value))
                ->icon(SolarisIcon::ProblemsDownload->resolve())
                ->color('gray')
                ->url(BatchFailureReport::downloadUrl($this->runId, $format)),
            [BatchReportFormat::Csv, BatchReportFormat::Xlsx],
        );
    }

    /**
     * The review page's access check: the run exists, was staged and is in the
     * current tenant (else 404), the signed-in user is the one it was opened for,
     * and the run's policy lets them review it.
     */
    protected function authorizeRun(): void
    {
        $run = SolarisBatchRun::query()->find($this->runId);

        abort_if($run === null || ! is_array($run->meta['review'] ?? null), 404);
        abort_unless($run->belongsToCurrentTenant(), 404);
        abort_if(auth()->id() === null || (string) auth()->id() !== $this->reviewerId, 403);

        try {
            $run->ensureReviewer(auth()->user());
        } catch (StagedRunException $e) {
            abort(403, $e->getMessage());
        }

        $this->loadedRun = $run;
    }
}
