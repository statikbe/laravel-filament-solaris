<?php

namespace Statikbe\FilamentSolaris\Generation\Concerns;

use Closure;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Contracts\AfterChunkWritten;
use Statikbe\FilamentSolaris\Contracts\AfterWritten;

/**
 * The afterWritten / afterChunkWritten hooks of a results destination: one of
 * each, a Closure (inline only) or a class-string resolved from the container.
 */
trait HasWriteHooks
{
    /** @var class-string<AfterWritten>|Closure|null */
    protected string|Closure|null $afterWritten = null;

    /** @var class-string<AfterChunkWritten>|Closure|null */
    protected string|Closure|null $afterChunkWritten = null;

    /**
     * Run after each successfully written row.
     *
     * @param  class-string<AfterWritten>|Closure  $hook
     */
    public function afterWritten(string|Closure $hook): static
    {
        $this->afterWritten = self::validateWriteHook($this->afterWritten, $hook, 'afterWritten', AfterWritten::class);

        return $this;
    }

    /**
     * Run once per AI call with every row of that call that was written.
     *
     * @param  class-string<AfterChunkWritten>|Closure  $hook
     */
    public function afterChunkWritten(string|Closure $hook): static
    {
        $this->afterChunkWritten = self::validateWriteHook($this->afterChunkWritten, $hook, 'afterChunkWritten', AfterChunkWritten::class);

        return $this;
    }

    /** @return class-string<AfterWritten>|Closure|null */
    public function getAfterWritten(): string|Closure|null
    {
        return $this->afterWritten;
    }

    /** @return class-string<AfterChunkWritten>|Closure|null */
    public function getAfterChunkWritten(): string|Closure|null
    {
        return $this->afterChunkWritten;
    }

    /**
     * @param  class-string  $interface
     */
    private static function validateWriteHook(string|Closure|null $current, string|Closure $hook, string $setter, string $interface): string|Closure
    {
        if ($current !== null) {
            throw new InvalidArgumentException("AiGenerator: a results destination has one ->{$setter}() hook; it was already set.");
        }

        if (is_string($hook) && ! is_subclass_of($hook, $interface)) {
            throw new InvalidArgumentException("AiGenerator: ->{$setter}() expects a Closure or a class implementing {$interface}; got {$hook}.");
        }

        return $hook;
    }
}
