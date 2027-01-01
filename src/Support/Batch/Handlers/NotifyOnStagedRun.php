<?php

namespace Statikbe\FilamentSolaris\Support\Batch\Handlers;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\BatchReportFormat;
use Statikbe\FilamentSolaris\Support\Batch\FailureReasons;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunReviewUrl;
use Throwable;

/**
 * The end of a queued staging run (spec 60), told to the user who staged it as
 * a database notification (the worker has no session):
 *
 * - `Staged`: "ready for review" with the ready and failed row counts, and a
 *   link to the review page when one resolves ({@see StagedRunReviewUrl});
 * - `Failed`: "preparing the review failed" and why, with the failure report download
 *   actions when the run attaches one and recorded failures.
 *
 * Follows its own switch, `batch_tracking.review.notify` (on by default),
 * not the completion one: the review is otherwise never announced. A run without a user, or one whose user
 * cannot be resolved, gets a log line instead.
 */
final class NotifyOnStagedRun
{
    public function handle(SolarisBatchRun $run): void
    {
        if (! FilamentSolaris::config()->shouldNotifyOnStagedReview()) {
            return;
        }

        $notification = match ($run->status) {
            BatchRunStatus::Failed => $this->failed($run),
            BatchRunStatus::Completed => $this->nothingFound(),
            default => $this->ready($run),
        };

        try {
            $user = $run->getUser() ?? throw new \RuntimeException('no resolvable notifiable for run '.$run->id);

            $notification->sendToDatabase($user);
        } catch (Throwable $e) {
            Log::warning('FilamentSolaris: staged run notification could not be delivered ('.$e->getMessage().'); run '.$run->id.' is '.$run->status->value.'.');
        }
    }

    private function ready(SolarisBatchRun $run): Notification
    {
        $counts = $run->stagedRowCounts();

        $notification = $counts['failed'] > 0
            ? Notification::make()
                ->title(filament_solaris_trans('notifications.staged_ready_partial', ['count' => $counts['ready'], 'failed' => $counts['failed']]))
                ->warning()
            : Notification::make()
                ->title(filament_solaris_trans('notifications.staged_ready', ['count' => $counts['ready']]))
                ->success();

        $url = StagedRunReviewUrl::for($run);

        if ($url !== null) {
            $notification->actions([
                Action::make('open_review')
                    ->label(filament_solaris_trans('notifications.open_review'))
                    ->url($url),
            ]);
        }

        return $notification;
    }

    /** The run completed without a review: an empty source, or the AI found no records (spec 68). */
    private function nothingFound(): Notification
    {
        return Notification::make()
            ->title(filament_solaris_trans('notifications.nothing_found'))
            ->info();
    }

    private function failed(SolarisBatchRun $run): Notification
    {
        // FinalizeRun has copied the staged failures into the run's failures by now.
        $failed = $run->failed;

        $notification = Notification::make()
            // Without source rows, one failure is the AI call itself: no records to count.
            ->title($run->total === null && $failed <= 1
                ? filament_solaris_trans('notifications.staging_failed_without_rows')
                : filament_solaris_trans('notifications.staging_failed', [
                    'count' => max((int) $run->total, $failed),
                    'failed' => $failed,
                ]))
            ->body(e(FailureReasons::ofRun($run)->text()))
            ->danger();

        if (($run->meta['attach_failure_report'] ?? true) && $run->problems()->exists()) {
            $notification->actions([
                Action::make('download_failures_csv')
                    ->label(filament_solaris_trans('notifications.download_failures_csv'))
                    ->url(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Csv), shouldOpenInNewTab: true),
                Action::make('download_failures_xlsx')
                    ->label(filament_solaris_trans('notifications.download_failures_xlsx'))
                    ->url(BatchFailureReport::downloadUrl($run->id, BatchReportFormat::Xlsx), shouldOpenInNewTab: true),
            ]);
        }

        return $notification;
    }
}
