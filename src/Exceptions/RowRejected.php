<?php

namespace Statikbe\FilamentSolaris\Exceptions;

use RuntimeException;
use Statikbe\FilamentSolaris\Contracts\RejectsRow;

/**
 * A deliberate rejection of a row, with a reason a reviewer may read
 * ({@see RejectsRow}): `throw RowRejected::because('A user with this email already exists.')`.
 */
final class RowRejected extends RuntimeException implements RejectsRow
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
