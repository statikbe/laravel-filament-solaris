<?php

namespace Statikbe\FilamentSolaris\Support\Concerns;

use ReflectionMethod;

/**
 * Keeps a serialized value object readable across versions: a payload stored
 * before a constructor property existed (an encrypted staged-run config, a
 * queued job) gets that property's default instead of leaving it uninitialized.
 * The serialized form is PHP's default (no __serialize()), so payloads written
 * before and after this trait read the same.
 *
 * @internal
 */
trait UnserializesWithDefaults
{
    /** @param  array<string, mixed>  $data */
    public function __unserialize(array $data): void
    {
        foreach ((new ReflectionMethod(static::class, '__construct'))->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, $data)) {
                $this->{$name} = $data[$name];
            } elseif ($parameter->isDefaultValueAvailable()) {
                $this->{$name} = $parameter->getDefaultValue();
            }
        }
    }
}
