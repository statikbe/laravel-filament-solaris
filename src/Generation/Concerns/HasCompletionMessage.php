<?php

namespace Statikbe\FilamentSolaris\Generation\Concerns;

use Closure;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Contracts\CompletionMessage;

/**
 * A custom completion-notification title for a run (spec 56): a
 * {@see CompletionMessage} class (resolved from the container) or a
 * Closure(BatchSummary, array $results): ?string — a Closure runs inline only.
 */
trait HasCompletionMessage
{
    /** @var class-string<CompletionMessage>|Closure|null */
    protected string|Closure|null $completionMessage = null;

    /** @param  class-string<CompletionMessage>|Closure  $message */
    public function completionMessage(string|Closure $message): static
    {
        if (is_string($message) && ! is_subclass_of($message, CompletionMessage::class)) {
            throw new InvalidArgumentException('AiGenerator: '.class_basename(static::class).'::completionMessage() expects a Closure or a class implementing '.CompletionMessage::class."; got {$message}.");
        }

        $this->completionMessage = $message;

        return $this;
    }

    /** @return class-string<CompletionMessage>|Closure|null */
    public function getCompletionMessage(): string|Closure|null
    {
        return $this->completionMessage;
    }
}
