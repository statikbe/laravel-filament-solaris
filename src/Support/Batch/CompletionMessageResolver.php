<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;
use Statikbe\FilamentSolaris\Jobs\FinalizeRun;
use Stringable;
use Throwable;

/**
 * Resolves a run's custom completion message onto its summary (spec 56), after
 * the summary (with its results) is built and before the completion handlers run.
 * Shared by the inline ({@see Runners\InlineRunner}) and queued
 * ({@see FinalizeRun}) paths.
 */
final class CompletionMessageResolver
{
    /**
     * A non-empty string (or Stringable) becomes the summary's message; null / '' (or no message
     * configured) keeps the default title. A throwing message is report()-ed and
     * the default title is kept — the run itself has already finished.
     *
     * @param  class-string<CompletionMessage>|Closure|null  $message  a class is resolved from the container
     */
    public static function apply(string|Closure|null $message, BatchSummary $summary): BatchSummary
    {
        if ($message === null) {
            return $summary;
        }

        try {
            $text = $message instanceof Closure
                ? $message($summary, $summary->results)
                : app($message)->message($summary, $summary->results);
        } catch (Throwable $e) {
            report($e);

            return $summary;
        }

        if ($text instanceof Stringable) {
            $text = (string) $text;
        }

        return is_string($text) && $text !== '' ? $summary->withMessage($text) : $summary;
    }
}
