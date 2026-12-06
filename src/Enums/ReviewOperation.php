<?php

namespace Statikbe\FilamentSolaris\Enums;

use Closure;
use Filament\Notifications\Notification;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Inline;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Throwable;

/**
 * What the review component asks its host to do with a Staged run (spec 59).
 * The component never holds a generator: it dispatches
 * {@see ReviewStagedRun::REQUESTED} with
 * one of these, and the host — which can build the generator configured like
 * the one that staged the run — calls {@see self::handle()}.
 */
enum ReviewOperation: string
{
    case Refine = 'refine';
    case Commit = 'commit';
    case Discard = 'discard';

    /**
     * Run the operation on the generator. The generator checks the acting user
     * and the run's status itself.
     *
     * @throws StagedRunException
     */
    public function perform(AiGenerator $generator, SolarisBatchRun $run, ?string $message = null, ?Inline $options = null): void
    {
        match ($this) {
            self::Refine => $generator->refine($run, filled($message) ? $message : null, $options),
            self::Commit => $generator->commit($run, $options),
            self::Discard => $generator->discard($run),
        };
    }

    /**
     * Handle a review request from the UI: load the run, authorise the signed-in
     * user as its reviewer ({@see SolarisBatchRun::ensureReviewer()} — the run's
     * owner, or whom its configurator's canReview() allows; a run without a user
     * is refused), and only then build the generator
     * and perform the operation. The check uses `auth()->user()`, never the
     * generator's `forUser()`, so a host cannot widen it.
     *
     * Tells the user how it went through Filament notifications: a refusal
     * ({@see StagedRunException}) shows its translated message; any other error
     * is reported and shown as a translated failure title — its message only
     * with `app.debug` on. A commit's own completion notification comes from its
     * completion handlers. Returns whether the operation went through.
     *
     * @param  Closure(SolarisBatchRun): AiGenerator  $generator  builds the generator for the authorised run
     * @param  Inline|(Closure(SolarisBatchRun): ?Inline)|null  $options
     */
    public function handle(string $runId, Closure $generator, ?string $message = null, Inline|Closure|null $options = null): bool
    {
        $run = SolarisBatchRun::query()->find($runId);

        if ($run === null) {
            Notification::make()->danger()->title((string) filament_solaris_trans('review.notifications.not_found'))->send();

            return false;
        }

        try {
            $run->ensureReviewer(auth()->user());

            $this->perform(
                $generator($run),
                $run,
                // The event comes from the client: cap the message like the form does.
                $message === null ? null : mb_substr($message, 0, ReviewStagedRun::MESSAGE_MAX_LENGTH),
                $options instanceof Closure ? $options($run) : $options,
            );
        } catch (StagedRunException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();

            return false;
        } catch (Throwable $e) {
            report($e);

            // Exception messages can carry provider or SQL details: users get the
            // translated title only, developers the message with app.debug on.
            $notification = Notification::make()
                ->danger()
                ->title((string) filament_solaris_trans('review.notifications.'.$this->value.'_failed'));

            if (config('app.debug')) {
                $notification->body($e->getMessage());
            }

            $notification->send();

            return false;
        }

        match ($this) {
            self::Refine => Notification::make()->success()->title((string) filament_solaris_trans('review.notifications.refined'))->send(),
            self::Discard => Notification::make()->success()->title((string) filament_solaris_trans('review.notifications.discarded'))->send(),
            self::Commit => null,
        };

        return true;
    }
}
