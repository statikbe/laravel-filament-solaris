<?php

namespace Statikbe\FilamentSolaris\Filament\Pages;

use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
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
use Statikbe\FilamentSolaris\Support\Batch\StagedRunTenant;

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

    /**
     * The failure report links, for the run's user only: the report keeps
     * every reason as recorded (exception messages included), so colleagues
     * reviewing the run get the page's generic reasons, not the report.
     *
     * @return array<string, string> format => signed download URL, empty when the run has no problems or the viewer did not start it
     */
    #[Unexposed]
    public function reportUrls(): array
    {
        $run = $this->run();
        $viewer = auth()->id();

        if ($run->user_id === null || $viewer === null || (string) $viewer !== $run->user_id || ! $run->problems()->exists()) {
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
     * enabled, or null when no panel can show it. Used by {@see StagedRunReviewUrl}
     * when the app registers no resolver of its own; it resolves the panels
     * (and the run's tenant) itself, so it also works in a queue worker.
     *
     * The panel must fit the run's trusted tenant: a run staged in a tenant
     * goes to a panel with tenancy over that tenant's model (the URL carries
     * the tenant), a run without one to a panel without tenancy. Of those, the
     * current panel comes first, then the first the run's user may access
     * (`FilamentUser::canAccessPanel()`), else the first one. A user model
     * that is not a `FilamentUser` cannot be asked; panels in their registry
     * order are used then.
     *
     * Without a `$viewer` (a notification built in a queue worker) the panel's
     * visibility gate ({@see FilamentSolarisPlugin::visible()}) is not
     * evaluated — it may depend on the request — so a gate that shuts the
     * recipient out makes the link a 403. With a `$viewer` (the signed-in user
     * of a real request, e.g. Resume) only panels whose gate is open and that
     * the viewer may access count, so the link never leads to a refusal.
     */
    public static function urlFor(SolarisBatchRun $run, ?Authenticatable $viewer = null): ?string
    {
        if (! static::canBeReviewedHere($run)) {
            return null;
        }

        try {
            $runTenant = AiGenerator::stagedReviewTenant($run);
        } catch (InvalidArgumentException) {
            return null;
        }

        $tenantModel = $runTenant === null ? null : StagedRunTenant::resolve($runTenant);

        if ($runTenant !== null && $tenantModel === null) {
            return null;
        }

        $current = Filament::getCurrentPanel();
        $panels = Filament::getPanels();

        if ($current !== null) {
            $panels = [$current->getId() => $current, ...$panels];
        }

        $candidates = [];

        foreach ($panels as $panel) {
            $plugin = $panel->hasPlugin('filament-solaris') ? $panel->getPlugin('filament-solaris') : null;

            if (! $plugin instanceof FilamentSolarisPlugin || ! $plugin->hasReviews()) {
                continue;
            }

            if ($viewer !== null && (! $plugin->isVisible() || ($viewer instanceof FilamentUser && ! $viewer->canAccessPanel($panel)))) {
                continue;
            }

            $fits = $panel->hasTenancy()
                ? $tenantModel !== null && is_a($tenantModel, (string) $panel->getTenantModel())
                : $tenantModel === null;

            if ($fits && Route::has(static::getRouteName($panel))) {
                $candidates[] = $panel;
            }
        }

        if ($candidates === []) {
            return null;
        }

        $user = $viewer ?? $run->getUser();
        $panel = $user instanceof FilamentUser
            ? (collect($candidates)->first(fn (Panel $panel): bool => $user->canAccessPanel($panel)) ?? $candidates[0])
            : $candidates[0];

        return static::getUrl(['run' => $run->getKey()], panel: $panel->getId(), tenant: $tenantModel);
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
     * The page's access check: the run exists, was staged (it has review
     * meta) and in the current tenant — else 404, revealing nothing — the user
     * who opened the page is still the signed-in one, and the run's policy
     * lets them review it.
     */
    protected function authorizeReview(): void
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
