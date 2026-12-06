<?php

namespace Statikbe\FilamentSolaris\Enums;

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
     * Load the run, perform the operation and tell the user how it went through
     * Filament notifications: a refusal ({@see StagedRunException}) shows its
     * translated message; any other error is reported and shown as a failure.
     * A commit's own completion notification comes from its completion handlers.
     * Returns whether the operation went through.
     */
    public function handle(AiGenerator $generator, string $runId, ?string $message = null, ?Inline $options = null): bool
    {
        $run = SolarisBatchRun::query()->find($runId);

        if ($run === null) {
            Notification::make()->danger()->title((string) filament_solaris_trans('review.notifications.not_found'))->send();

            return false;
        }

        try {
            $this->perform($generator, $run, $message, $options);
        } catch (StagedRunException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();

            return false;
        } catch (Throwable $e) {
            report($e);

            Notification::make()
                ->danger()
                ->title((string) filament_solaris_trans('review.notifications.'.$this->value.'_failed'))
                ->body($e->getMessage())
                ->send();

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
