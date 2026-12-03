<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;

/**
 * Which class started the AI call that is running now (an action class, or
 * the generator for a headless run).
 *
 * laravel/ai hands a fake's reply closure the prompt but not the agent, so the
 * test fakes read the caller from here to answer each call with the right
 * fake. Calls nest (a stack), and the outer caller comes back in `finally`.
 */
final class AiCallContext
{
    /**
     * @var list<string>
     */
    private static array $callers = [];

    /**
     * Run the call with the given class as its caller.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $call
     * @return TReturn
     */
    public static function run(string $callerClass, Closure $call): mixed
    {
        self::$callers[] = $callerClass;

        try {
            return $call();
        } finally {
            array_pop(self::$callers);
        }
    }

    /**
     * The class that started the current AI call, or null outside one.
     */
    public static function current(): ?string
    {
        return self::$callers === [] ? null : self::$callers[array_key_last(self::$callers)];
    }
}
