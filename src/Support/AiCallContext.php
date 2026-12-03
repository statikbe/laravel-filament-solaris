<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;

/**
 * Which class started the AI call that is running now (an action class, or
 * the generator for a headless run), and what the call is about.
 *
 * laravel/ai hands a fake's reply closure the prompt but not the agent, so the
 * test fakes read the caller from here to answer each call with the right
 * fake, and the call's {@see AiCallDescriptor} to record it. Calls nest (a
 * stack), and the outer call comes back in `finally`.
 */
final class AiCallContext
{
    /**
     * @var list<array{0: string, 1: ?AiCallDescriptor}>
     */
    private static array $calls = [];

    /**
     * Run the call with the given class as its caller.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $call
     * @return TReturn
     */
    public static function run(string $callerClass, Closure $call, ?AiCallDescriptor $descriptor = null): mixed
    {
        self::$calls[] = [$callerClass, $descriptor];

        try {
            return $call();
        } finally {
            array_pop(self::$calls);
        }
    }

    /**
     * The class that started the current AI call, or null outside one.
     */
    public static function current(): ?string
    {
        return self::$calls === [] ? null : self::$calls[array_key_last(self::$calls)][0];
    }

    /**
     * What the current AI call is about, or null outside one or when its caller gave none.
     */
    public static function descriptor(): ?AiCallDescriptor
    {
        return self::$calls === [] ? null : self::$calls[array_key_last(self::$calls)][1];
    }
}
