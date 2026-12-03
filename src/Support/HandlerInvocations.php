<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;
use Illuminate\Container\Container;

/**
 * Tells an observer what an action handed to the app's handler closure.
 *
 * Actions call {@see notify()} on every handler invocation, faked or not; it
 * does nothing unless something observes. The test fakes observe it to record
 * what the handler received (`AiGenerateAction::assertHandledWith()`), so the
 * action never needs to know whether it is faked. A plain hook rather than an
 * event, so `Event::fake()` in a test doesn't swallow it.
 *
 * The observer lives in the application container, so it starts empty with
 * every application.
 *
 * @internal Plumbing between the actions and the Solaris test fakes; not part of the public API.
 */
final class HandlerInvocations
{
    /**
     * @param  Closure(string, mixed): void  $observer
     */
    private function __construct(private readonly Closure $observer) {}

    /**
     * Observe handler invocations: the observer gets the calling class and the
     * payload. Null stops observing.
     *
     * @param  (Closure(string $callerClass, mixed $payload): void)|null  $observer
     */
    public static function observe(?Closure $observer): void
    {
        $container = Container::getInstance();

        if ($observer === null) {
            $container->forgetInstance(self::class);

            return;
        }

        $container->instance(self::class, new self($observer));
    }

    /**
     * The given class is about to hand the payload to the app's handler.
     */
    public static function notify(string $callerClass, mixed $payload): void
    {
        $container = Container::getInstance();

        if ($container->bound(self::class)) {
            ($container->make(self::class)->observer)($callerClass, $payload);
        }
    }
}
