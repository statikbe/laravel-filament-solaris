<?php

namespace Statikbe\FilamentSolaris\Support\Retry;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads a provider's Retry-After header from an exception chain: seconds
 * (integer or decimal, rounded up; negative is ignored) or an RFC 7231
 * HTTP-date (a past date is 0). Anything else is ignored (null).
 */
final class RetryAfter
{
    /** RFC 7231 IMF-fixdate. Written out because PHP 8.5 deprecates the DATE_RFC7231 constant. */
    private const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    public static function seconds(Throwable $e): ?int
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof RequestException || $current->response === null) {
                continue;
            }

            return self::parse(trim($current->response->header('Retry-After')));
        }

        return null;
    }

    private static function parse(string $header): ?int
    {
        if (is_numeric($header)) {
            $seconds = (float) $header;

            return $seconds < 0 ? null : (int) ceil($seconds);
        }

        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE_FORMAT, $header, new DateTimeZone('UTC'));

        if ($date === false) {
            return null;
        }

        return max(0, $date->getTimestamp() - Carbon::now()->getTimestamp());
    }
}
