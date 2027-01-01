<?php

namespace Statikbe\FilamentSolaris\Support;

use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Laravel\Ai\Exceptions\AiException;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Support\Batch\FailureLog;

class SolarisNotification
{
    /**
     * Handle an AI exception by reporting it and sending a danger notification
     * that says what the user can do about it ({@see FailureReason}).
     */
    public static function sendAiErrorNotification(AiException $e, ?string $actionName = null): void
    {
        report($e);

        Notification::make()
            ->title(static::aiErrorText($e, $actionName))
            ->danger()
            ->send();
    }

    /**
     * What the user reads about a failed AI call. `$texts` replaces the text of a
     * reason by another translation; an error without a text of its own gets
     * `$general`, and is noted in the failure log.
     *
     * @param  array<value-of<FailureReason>, string>  $texts  translation keys by reason
     */
    public static function aiErrorText(AiException $e, ?string $actionName, string $general = 'notifications.error', array $texts = []): string
    {
        $reason = FailureReason::fromThrowable($e);

        if ($reason === FailureReason::Unknown) {
            FailureLog::noUserFacingReason(FailureReason::causeOf($e), ['action' => $actionName, 'message' => $e->getMessage()]);
        }

        $key = $texts[$reason->value] ?? match ($reason) {
            FailureReason::Unknown, FailureReason::Other, FailureReason::Message => $general,
            default => null,
        };

        return $key === null ? $reason->text() : (string) filament_solaris_trans($key);
    }

    /**
     * Send appropriate notification based on filled/failed fields.
     *
     * @param  array<string>  $filledLabels
     * @param  array<string>  $failedLabels
     */
    public static function sendResultNotifications(array $filledLabels, array $failedLabels): void
    {
        if (! empty($filledLabels) && empty($failedLabels)) {
            Notification::make()
                ->title(filament_solaris_trans('notifications.success', ['fields' => static::formatFieldList($filledLabels)]))
                ->success()
                ->send();
        } elseif (! empty($filledLabels)) {   // reached only when $failedLabels is non-empty (first branch ruled out the empty case)
            Notification::make()
                ->title(filament_solaris_trans_choice('notifications.partial_failure', count($failedLabels), ['fields' => static::formatFieldList($failedLabels)]))
                ->warning()
                ->send();
        } else {
            Notification::make()
                ->title(filament_solaris_trans('notifications.error'))
                ->danger()
                ->send();
        }
    }

    /**
     * The AI answered, but with nothing for these fields, as an empty list.
     *
     * @param  array<string>  $fieldLabels
     */
    public static function sendNothingToChange(array $fieldLabels): void
    {
        Notification::make()
            ->title(filament_solaris_trans('notifications.nothing_to_change', ['fields' => static::formatFieldList($fieldLabels)]))
            ->info()
            ->send();
    }

    /** Why the AI isn't asked: {@see ComponentFactory::prepare()}. */
    public static function sendCannotFill(string $message): void
    {
        Notification::make()
            ->title($message)
            ->warning()
            ->send();
    }

    /** What the AI changed in the items of a repeater (spec 74). */
    public static function sendItemsChanged(string $fieldLabel, WriteResult $result): void
    {
        $lines = [];

        foreach (['items_changed' => (int) $result->changed, 'items_added' => $result->added] as $key => $count) {
            if ($count > 0) {
                $lines[] = filament_solaris_trans_choice("notifications.{$key}", $count, ['count' => $count, 'field' => "'{$fieldLabel}'"]);
            }
        }

        if ($lines !== []) {
            Notification::make()
                ->title($lines[0])
                ->body($lines[1] ?? null)
                ->success()
                ->send();
        }

        if ($result->skipped > 0) {
            Notification::make()
                ->title(filament_solaris_trans_choice('notifications.items_skipped', $result->skipped, ['count' => $result->skipped, 'field' => "'{$fieldLabel}'"]))
                ->warning()
                ->send();
        }
    }

    /** Items the AI gave that a repeater had no room for (spec 66). */
    public static function sendItemsDidNotFit(string $fieldLabel, int $count): void
    {
        Notification::make()
            ->title(filament_solaris_trans_choice('notifications.items_did_not_fit', $count, ['count' => $count, 'field' => "'{$fieldLabel}'"]))
            ->warning()
            ->send();
    }

    /**
     * Handle an AI exception for image generation.
     */
    public static function sendImageGenerationErrorNotification(AiException $e, ?string $actionName = null): void
    {
        report($e);

        Notification::make()
            ->title(static::aiErrorText($e, $actionName, 'notifications.image_generation_error', [
                FailureReason::RateLimited->value => 'notifications.image_generation_rate_limited',
            ]))
            ->danger()
            ->send();
    }

    /**
     * Format a list of field labels for display in notifications.
     *
     * @param  array<string>  $labels
     */
    public static function formatFieldList(array $labels): string
    {
        $quoted = array_map(fn (string $label): string => "'{$label}'", $labels);

        return Arr::join($quoted, ', ', ' & ');
    }
}
