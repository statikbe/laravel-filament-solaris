<?php

namespace Statikbe\FilamentSolaris\Support\Retry;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads a provider's Retry-After header (delta-seconds or HTTP-date) from an exception chain.
 */
final class RetryAfter
{
    public static function seconds(Throwable $e): ?int
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof RequestException || $current->response === null) {
                continue;
            }

            $header = trim($current->response->header('Retry-After'));

            if ($header === '') {
                return null;
            }

            if (ctype_digit($header)) {
                return (int) $header;
            }

            $timestamp = strtotime($header);

            return $timestamp === false ? null : max(0, $timestamp - Carbon::now()->getTimestamp());
        }

        return null;
    }
}
