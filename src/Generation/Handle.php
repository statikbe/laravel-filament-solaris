<?php

namespace Statikbe\FilamentSolaris\Generation;

use Closure;
use InvalidArgumentException;
use Statikbe\FilamentSolaris\Contracts\ChunkHandler;
use Statikbe\FilamentSolaris\Contracts\RowHandler;

/**
 * A results destination that hands generated rows to custom code: per row
 * (`using`) or per AI call (`bulk`). A Closure runs inline only; a class-string
 * is resolved from the container.
 */
final class Handle
{
    /**
     * @param  class-string<RowHandler>|class-string<ChunkHandler>|Closure  $handler
     */
    private function __construct(
        protected string|Closure $handler,
        protected bool $perChunk,
    ) {}

    /** @param  class-string<RowHandler>|Closure  $handler */
    public static function using(string|Closure $handler): self
    {
        self::validate($handler, RowHandler::class, 'using');

        return new self($handler, false);
    }

    /** @param  class-string<ChunkHandler>|Closure  $handler */
    public static function bulk(string|Closure $handler): self
    {
        self::validate($handler, ChunkHandler::class, 'bulk');

        return new self($handler, true);
    }

    /** @return class-string<RowHandler>|class-string<ChunkHandler>|Closure */
    public function getHandler(): string|Closure
    {
        return $this->handler;
    }

    public function isPerChunk(): bool
    {
        return $this->perChunk;
    }

    /** @param  class-string  $interface */
    private static function validate(string|Closure $handler, string $interface, string $factory): void
    {
        if (is_string($handler) && ! is_subclass_of($handler, $interface)) {
            throw new InvalidArgumentException("AiGenerator: Handle::{$factory}() expects a Closure or a class implementing {$interface}; got {$handler}.");
        }
    }
}
