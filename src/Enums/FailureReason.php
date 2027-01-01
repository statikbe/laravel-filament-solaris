<?php

namespace Statikbe\FilamentSolaris\Enums;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Throwable;

/**
 * Why a row or an AI call failed (spec 71), with the text a user gets to read.
 * Set where the failure is caught: the stored reason is an exception's message,
 * which a user must not see and which changes with the provider.
 */
enum FailureReason: string
{
    case RateLimited = 'rate_limited';
    case Overloaded = 'overloaded';
    case Timeout = 'timeout';
    case Connection = 'connection';
    /** Missing credits or a wrong API key: only an administrator can fix it. */
    case Unavailable = 'unavailable';
    case Incomplete = 'incomplete';
    /** Written for people: a rejected row, or the AI's own reason. Shown as written. */
    case Message = 'message';
    /** An AI call failed in a way that has no text here yet; logged, so it can get one. */
    case Unknown = 'unknown';
    /** No text by design: write, handler and file errors, and Solaris's own technical reasons. */
    case Other = 'other';

    private const MESSAGE_LENGTH = 200;

    /** HTTP statuses of an overloaded or unreachable provider. */
    private const OVERLOADED_STATUSES = [502, 503, 504, 520, 522, 524, 529];

    /** Why an AI call failed; looks through the exceptions it is wrapped in. */
    public static function fromThrowable(Throwable $e): self
    {
        $connectionFailed = false;

        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $reason = match (true) {
                $cause instanceof BatchGenerationException => $cause->failureReason,
                $cause instanceof RateLimitedException => self::RateLimited,
                $cause instanceof ProviderOverloadedException => self::Overloaded,
                $cause instanceof InsufficientCreditsException, $cause instanceof InvalidApiKeyException => self::Unavailable,
                $cause instanceof ConnectionException && preg_match('/timed? ?out|cURL error 28/i', $cause->getMessage()) === 1 => self::Timeout,
                $cause instanceof RequestException => self::fromStatus($cause->response->status()),
                default => null,
            };

            if ($reason !== null) {
                return $reason;
            }

            $connectionFailed = $connectionFailed || $cause instanceof ConnectionException || $cause instanceof ProviderConnectionException;
        }

        return $connectionFailed ? self::Connection : self::Unknown;
    }

    /** The class of what went wrong: without the wrappers that only repeat its message. */
    public static function causeOf(Throwable $e): string
    {
        while ($e->getPrevious() !== null && ($e instanceof BatchGenerationException || $e::class === AiException::class)) {
            $e = $e->getPrevious();
        }

        return ($e instanceof BatchGenerationException ? $e->exception : null) ?? $e::class;
    }

    /** What the user reads. `$message` is the reason itself, only used by {@see self::Message}. */
    public function text(?string $message = null): string
    {
        if ($this === self::Message && filled($message)) {
            return Str::limit($message, self::MESSAGE_LENGTH);
        }

        return (string) filament_solaris_trans(match ($this) {
            self::RateLimited => 'notifications.rate_limited',
            self::Overloaded => 'notifications.overloaded',
            self::Timeout => 'notifications.timeout',
            self::Connection => 'failure_reasons.connection',
            self::Unavailable => 'failure_reasons.unavailable',
            self::Incomplete => 'failure_reasons.incomplete',
            self::Message, self::Unknown, self::Other => 'failure_reasons.other',
        });
    }

    private static function fromStatus(int $status): ?self
    {
        return match (true) {
            in_array($status, [401, 402, 403], true) => self::Unavailable,
            $status === 408 => self::Timeout,
            $status === 429 => self::RateLimited,
            in_array($status, self::OVERLOADED_STATUSES, true) => self::Overloaded,
            default => null,
        };
    }
}
