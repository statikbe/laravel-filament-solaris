<?php

namespace Statikbe\FilamentSolaris\Support\Batch\Handlers;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\Support\Batch\BatchCompletionHandler;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\BatchReportFormat;
use Statikbe\FilamentSolaris\Support\Batch\BatchSummary;

/**
 * Framework-default completion handler: a Filament notification summarising the
 * run. Inline (a live request) flashes a session toast; queued (worker, no
 * session) sends a database notification to the initiating user — and to the
 * user who approved a queued review, when that is someone else (spec 60;
 * without the failure-report links, which stay with the run's user) — defensively falling back to a log line when no notifiable can be resolved.
 */
final class NotifyOnBatchCompletion implements BatchCompletionHandler
{
    public function handle(BatchSummary $summary): void
    {
        if (! FilamentSolaris::config()->shouldNotifyOnBatchCompletion()) {
            return;
        }

        $notification = $this->buildNotification($summary);

        // Tracked/queued runs persist to the database notification (the bell), which
        // carries the download actions. Inline runs additionally flash for immediacy.
        if ($summary->runId !== null) {
            $this->sendToRunUser($notification, $summary);
        }

        if (! $summary->queued) {
            $notification->send();
        }
    }

    protected function buildNotification(BatchSummary $summary, bool $withReport = true): Notification
    {
        if ($this->onlyCallFailed($summary)) {
            $notification = Notification::make()
                ->title(filament_solaris_trans('notifications.batch_failed_without_rows'))
                ->danger();
        } elseif ($summary->status === BatchRunStatus::Failed) {
            // "X of Y not processed" — Y is succeeded+failed (total()); discarded
            // outputs are excluded intentionally (they're a separate, AI-side counter).
            $notification = Notification::make()
                ->title(filament_solaris_trans('notifications.batch_failed', ['count' => $summary->total(), 'failed' => $summary->failed]))
                ->danger();
        } elseif ($summary->failed > 0) {
            $notification = Notification::make()
                ->title(filament_solaris_trans('notifications.batch_partial_failure', [
                    'count' => $summary->succeeded,
                    'failed' => $summary->failed,
                ]))
                ->warning();
        } elseif ($summary->nothingFound) {
            $notification = Notification::make()
                ->title(filament_solaris_trans('notifications.nothing_found'))
                ->info();
        } else {
            $notification = Notification::make()
                ->title(filament_solaris_trans('notifications.batch_completed', ['count' => $summary->succeeded]))
                ->success();
        }

        $notification->body($summary->failureReason === null ? null : e($summary->failureReason));

        if ($withReport && $this->shouldAttachReport($summary)) {
            $runId = (string) $summary->runId;
            $notification->actions([
                Action::make('download_failures_csv')
                    ->label(filament_solaris_trans('notifications.download_failures_csv'))
                    ->url(BatchFailureReport::downloadUrl($runId, BatchReportFormat::Csv), shouldOpenInNewTab: true),
                Action::make('download_failures_xlsx')
                    ->label(filament_solaris_trans('notifications.download_failures_xlsx'))
                    ->url(BatchFailureReport::downloadUrl($runId, BatchReportFormat::Xlsx), shouldOpenInNewTab: true),
            ]);
        }

        // A custom completion message (spec 56) replaces only the title.
        if ($summary->message !== null) {
            $notification->title($summary->message);
        }

        return $notification;
    }

    /**
     * A run without source rows whose one AI call failed, or that was cancelled
     * before it: no records to count, "1 of 1" would be the call itself.
     */
    protected function onlyCallFailed(BatchSummary $summary): bool
    {
        if ($summary->succeeded > 0 || $summary->failed > 1 || $summary->failureReason === null) {
            return false;
        }

        $run = $summary->run();

        return $run !== null && $run->total === null;
    }

    protected function shouldAttachReport(BatchSummary $summary): bool
    {
        if (($summary->failed === 0 && $summary->hookErrors === 0) || $summary->runId === null) {
            return false;
        }

        // Resolved at dispatch and stashed in run.meta: on AiGenerateAction the
        // ->withFailureReport() override or the global config; on a headless run
        // the Inline/Queued ->failureReport() option (defaults to true).
        return (bool) $summary->run()?->meta['attach_failure_report'];
    }

    protected function sendToRunUser(Notification $notification, BatchSummary $summary): void
    {
        try {
            // The run's user, and the colleague who approved a queued review (spec 60).
            $run = $summary->run();
            $notifiables = $run?->getNotifiables() ?? [];

            if ($run === null || $notifiables === []) {
                throw new \RuntimeException('no resolvable notifiable for run '.$summary->runId);
            }

            $runUser = $run->getUser();
            $colleagueNotification = null;

            foreach ($notifiables as $notifiable) {
                if ($runUser !== null && $notifiable->is($runUser)) {
                    $notification->sendToDatabase($notifiable);

                    continue;
                }

                // A colleague who approved: same summary, but no failure-report
                // links — the report carries raw error details meant for the
                // run's user only (spec 60).
                $colleagueNotification ??= $this->buildNotification($summary, withReport: false);
                $colleagueNotification->sendToDatabase($notifiable);
            }
        } catch (\Throwable $e) {
            // Only the queued path relies on database delivery; inline still flashes.
            if ($summary->queued) {
                Log::warning('FilamentSolaris: batch completion notification could not be delivered ('.$e->getMessage().'); '
                    .'run '.$summary->runId.' — '.$summary->succeeded.' ok, '.$summary->failed.' failed.');
            }
        }
    }
}
