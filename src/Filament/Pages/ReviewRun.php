<?php

namespace Statikbe\FilamentSolaris\Filament\Pages;

use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\FilamentSolarisPlugin;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Livewire\Concerns\HostsStagedReview;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\BatchReportFormat;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;

/**
 * The review page of one staged run (spec 60), at `solaris-reviews/{run}`:
 * the spec 59 review screen ({@see ReviewStagedRun}) as a full page, hosted
 * by this page ({@see HostsStagedReview}) with the generator rebuilt from the
 * run ({@see AiGenerator::fromStagedRun()}) and the options it was staged
 * with ({@see AiGenerator::stagedRunOptions()}).
 *
 * The page is bound to the run and to the user who opened it (both locked);
 * access ({@see SolarisBatchRun::ensureReviewer()}) is checked on mount and on
 * every later request. A run still preparing or being written shows that
 * state and polls; a failed run shows its failure report; a finished or
 * discarded one is closed.
 */
class ReviewRun extends Page
{
    use HostsStagedReview;

    /** Problems listed on a failed run's page; the report download has them all. */
    public const PROBLEMS_SHOWN = 50;

    protected static ?string $slug = 'solaris-reviews/{run}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament-solaris::pages.review-run';

    #[Locked]
    public string $runId;

    /** The auth identifier of the user who opened the page; another user cannot continue it. */
    #[Locked]
    public string $reviewerId;

    /** The run, loaded and authorised once per request. */
    protected ?SolarisBatchRun $loadedRun = null;

    public static function canAccess(): bool
    {
        return Reviews::canAccess();
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'solaris-reviews.review';
    }

    public function mount(string $run): void
    {
        $this->runId = $run;
        $this->reviewerId = (string) auth()->id();

        $this->authorizeReview();
        $this->openStagedReview($run);
    }

    public function hydrate(): void
    {
        $this->authorizeReview();
    }

    public function getTitle(): string|Htmlable
    {
        return (string) filament_solaris_trans('reviews.page.title', ['action' => Str::headline($this->run()->action_name)]);
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [
            Reviews::getUrl() => Reviews::getNavigationLabel(),
            (string) filament_solaris_trans('reviews.page.breadcrumb'),
        ];
    }

    #[Unexposed]
    public function run(): SolarisBatchRun
    {
        return $this->loadedRun ??= SolarisBatchRun::query()->findOrFail($this->runId);
    }

    /**
     * What the page shows: `preparing` (Staging), `review` (Staged), `writing`
     * (a queued approve running), `not_here` (staged, but its generator cannot
     * be rebuilt from the run), `failed`, `completed` or `closed`.
     */
    #[Unexposed]
    public function state(): string
    {
        $run = $this->run();

        return match (true) {
            $run->status === BatchRunStatus::Staging => 'preparing',
            $run->status === BatchRunStatus::Staged => static::canBeReviewedHere($run) ? 'review' : 'not_here',
            $run->status === BatchRunStatus::Processing && ($run->meta['staging']['committing'] ?? false) === true => 'writing',
            $run->status === BatchRunStatus::Failed => 'failed',
            $run->status === BatchRunStatus::Completed => 'completed',
            default => 'closed',
        };
    }

    /** Whether the page polls for the run to move on (preparing, writing). */
    #[Unexposed]
    public function polls(): bool
    {
        return in_array($this->state(), ['preparing', 'writing'], true);
    }

    /** @return Collection<int, SolarisBatchProblem> */
    #[Unexposed]
    public function problems(): Collection
    {
        return $this->run()->problems()->orderBy('id')->limit(self::PROBLEMS_SHOWN)->get();
    }

    /** @return array<string, string> format => signed download URL, empty when the run has no problems */
    #[Unexposed]
    public function reportUrls(): array
    {
        if (! $this->run()->problems()->exists()) {
            return [];
        }

        return [
            'csv' => BatchFailureReport::downloadUrl($this->runId, BatchReportFormat::Csv),
            'xlsx' => BatchFailureReport::downloadUrl($this->runId, BatchReportFormat::Xlsx),
        ];
    }

    #[Unexposed]
    public function indexUrl(): string
    {
        return Reviews::getUrl();
    }

    /**
     * Whether the review page can rebuild the run's generator, from the run's
     * meta hints: a stored config, nothing that cannot be restored, and a
     * configurator when something must be. Runs staged by an action whose
     * closures have no configurator are reviewed in the action's overlay only.
     */
    public static function canBeReviewedHere(SolarisBatchRun $run): bool
    {
        $review = $run->meta['review'] ?? null;

        return is_array($review)
            && is_string($review['config'] ?? null)
            && ($review['blockers'] ?? []) === []
            && (($review['restore'] ?? []) === [] || ($review['configurator'] ?? null) !== null);
    }

    /**
     * The review page URL of a run on a panel with {@see FilamentSolarisPlugin::reviews()}
     * enabled — the current panel when it has them, else the first panel that
     * does — or null when no panel has them. Used by {@see StagedRunReviewUrl}
     * when the app registers no resolver of its own; it resolves the panels
     * itself, so it also works in a queue worker. A panel with tenancy is
     * used only with a current tenant (a worker has none): register your own
     * resolver for tenant panels.
     */
    public static function urlFor(SolarisBatchRun $run): ?string
    {
        if (! static::canBeReviewedHere($run)) {
            return null;
        }

        $current = Filament::getCurrentPanel();
        $panels = Filament::getPanels();

        if ($current !== null) {
            $panels = [$current->getId() => $current, ...$panels];
        }

        foreach ($panels as $panel) {
            $plugin = $panel->hasPlugin('filament-solaris') ? $panel->getPlugin('filament-solaris') : null;

            if (! $plugin instanceof FilamentSolarisPlugin || ! $plugin->hasReviews()) {
                continue;
            }

            if ($panel->hasTenancy() && Filament::getTenant() === null) {
                continue;
            }

            if (! Route::has(static::getRouteName($panel))) {
                continue;
            }

            return static::getUrl(['run' => $run->getKey()], panel: $panel->getId());
        }

        return null;
    }

    protected function stagedReviewGenerator(SolarisBatchRun $run): AiGenerator
    {
        return AiGenerator::fromStagedRun($run);
    }

    protected function stagedReviewOptions(SolarisBatchRun $run): ?Inline
    {
        return AiGenerator::stagedRunOptions($run);
    }

    protected function stagedReviewHandled(string $runId, ReviewOperation $operation, bool $ok): void
    {
        $this->loadedRun = null;

        if ($ok && $operation === ReviewOperation::Commit && $this->state() === 'writing') {
            Notification::make()->info()->title((string) filament_solaris_trans('reviews.page.writing_started'))->send();
        }
    }

    /**
     * The page's access check: the run exists, the user who opened the page is
     * still the signed-in one, and the run's policy lets them review it.
     */
    protected function authorizeReview(): void
    {
        $run = SolarisBatchRun::query()->find($this->runId);

        abort_if($run === null, 404);
        abort_if(auth()->id() === null || (string) auth()->id() !== $this->reviewerId, 403);

        try {
            $run->ensureReviewer(auth()->user());
        } catch (StagedRunException $e) {
            abort(403, $e->getMessage());
        }

        $this->loadedRun = $run;
    }
}
