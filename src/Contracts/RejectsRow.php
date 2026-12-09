<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Statikbe\FilamentSolaris\Exceptions\RowRejected;

/**
 * Marks an exception as a deliberate rejection of a row, not an error (spec 62).
 *
 * Thrown while a row is written — by a `Handle` handler (per row; a `bulk`
 * handler rejects its whole chunk), or by a `Create` / `Update` write (a model
 * observer, say) — it fails the row with its message as written: no
 * `handler error:` / `write error:` prefix, not flagged as an error, so a
 * reviewer reads it as is. It is never retried and never report()ed. Inline,
 * queued and on review approve alike.
 *
 * Not from an `afterWritten` / `afterChunkWritten` hook: the row is written by
 * then, so it stays a hook error.
 *
 * {@see RowRejected} is a ready one.
 */
interface RejectsRow extends \Throwable {}
