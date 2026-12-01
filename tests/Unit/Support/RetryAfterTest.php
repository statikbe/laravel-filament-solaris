<?php

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Statikbe\FilamentSolaris\Support\Retry\RetryAfter;

function requestExceptionWith(array $headers): RequestException
{
    return new RequestException(new Response(new PsrResponse(429, $headers)));
}

it('parses delta seconds', function () {
    expect(RetryAfter::seconds(requestExceptionWith(['Retry-After' => '45'])))->toBe(45);
});

it('parses an HTTP date relative to now', function () {
    $this->freezeTime();
    $date = now()->addSeconds(30)->utc()->format('D, d M Y H:i:s').' GMT';

    expect(RetryAfter::seconds(requestExceptionWith(['Retry-After' => $date])))->toBe(30);
});

it('clamps past dates to zero', function () {
    $this->freezeTime();
    $date = now()->subMinute()->utc()->format('D, d M Y H:i:s').' GMT';

    expect(RetryAfter::seconds(requestExceptionWith(['Retry-After' => $date])))->toBe(0);
});

it('returns null when absent or unparsable', function () {
    expect(RetryAfter::seconds(requestExceptionWith([])))->toBeNull()
        ->and(RetryAfter::seconds(requestExceptionWith(['Retry-After' => 'soon'])))->toBeNull()
        ->and(RetryAfter::seconds(new RuntimeException('x')))->toBeNull();
});

it('walks the previous chain', function () {
    $wrapped = new RuntimeException('outer', 0, new RuntimeException('mid', 0, requestExceptionWith(['Retry-After' => '7'])));

    expect(RetryAfter::seconds($wrapped))->toBe(7);
});

it('rounds decimal seconds up', function () {
    expect(RetryAfter::seconds(requestExceptionWith(['Retry-After' => '1.5'])))->toBe(2);
});

it('rejects negative seconds', function () {
    expect(RetryAfter::seconds(requestExceptionWith(['Retry-After' => '-1'])))->toBeNull();
});

it('parses an RFC 7231 HTTP date', function () {
    $this->freezeTime();
    $date = now()->addSeconds(12)->toImmutable()->setTimezone('UTC')->format('D, d M Y H:i:s \G\M\T');

    expect(RetryAfter::seconds(requestExceptionWith(['Retry-After' => $date])))->toBe(12);
});

it('returns null for headers that are neither seconds nor an HTTP date', function (string $header) {
    expect(RetryAfter::seconds(requestExceptionWith(['Retry-After' => $header])))->toBeNull();
})->with(['tomorrow', '+1 hour', 'next monday', '2026-12-01 10:00:00', '1e3x']);
