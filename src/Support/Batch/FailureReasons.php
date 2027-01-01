<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Models\SolarisStagedRecord;

/**
 * The different reasons rows of a run failed for (spec 71): what its user reads
 * and what the log gets. Kept on the run in `meta.failure_reasons`, as the
 * problem rows only have the raw message.
 *
 * An approve moves the reasons of the staging to `meta.staging_failure_reasons`:
 * a row that failed then and is still there is looked up in it, so a reason the
 * reviewer has dealt with is not told again.
 */
final readonly class FailureReasons
{
    public const META = 'failure_reasons';

    public const STAGING_META = 'staging_failure_reasons';

    /** Reasons kept of each kind: the AI can give every row its own. */
    private const LIMIT_PER_KIND = 5;

    private const REASON_LENGTH = 500;

    /** @param  array<string, array{kind: string, exception: ?string, reason: string}>  $entries */
    private function __construct(private array $entries) {}

    /** @param  iterable<FailedRecord>  $failures */
    public static function fromFailures(iterable $failures): self
    {
        $entries = [];

        foreach ($failures as $failure) {
            $entries[] = [
                'kind' => $failure->kind->value,
                'exception' => $failure->exception,
                'reason' => self::shorten($failure->reason),
            ];
        }

        return self::distinct($entries);
    }

    /** @param  self::META|self::STAGING_META  $key */
    public static function ofRun(SolarisBatchRun $run, string $key = self::META): self
    {
        $entries = $run->meta[$key] ?? [];

        return self::distinct(is_array($entries) ? $entries : []);
    }

    /**
     * Add the reasons of these failures to the run. Jobs of a run fail at the
     * same time, so the `meta` in the database is merged under a lock. Never
     * throws: the failures themselves are recorded already.
     *
     * @param  array<int, FailedRecord>  $failures
     */
    public static function record(string $runId, array $failures): void
    {
        $new = self::fromFailures($failures);

        if ($new->isEmpty()) {
            return;
        }

        rescue(function () use ($runId, $new): void {
            // Usually every chunk fails for the same reason: no lock needed to see that. Not from a replica, which may lag.
            $run = SolarisBatchRun::query()->useWritePdo()->find($runId, ['id', 'meta']);

            if ($run === null || self::ofRun($run)->covers($new)) {
                return;
            }

            $run->getConnection()->transaction(function () use ($runId, $new): void {
                $run = SolarisBatchRun::query()->lockForUpdate()->find($runId, ['id', 'meta']);

                $run?->forceFill(['meta' => [
                    ...($run->meta ?? []),
                    self::META => self::ofRun($run)->merge($new)->toArray(),
                ]])->saveQuietly();
            });
        });
    }

    /**
     * The `meta` of a run that is being approved: why rows failed while staging,
     * apart from why writing them fails.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function moveToStaging(array $meta): array
    {
        if (isset($meta[self::META])) {
            $meta[self::STAGING_META] = $meta[self::META];
            unset($meta[self::META]);
        }

        return $meta;
    }

    /** A failed staged row as the failure it was; its kind is only on the run. */
    public function failedRecord(SolarisStagedRecord $row, mixed $identifier, mixed $input): FailedRecord
    {
        $entry = $this->find((string) $row->reason);

        return new FailedRecord(
            $identifier,
            (string) $row->reason,
            $input,
            $row->is_error,
            self::kind($entry),
            $entry['exception'] ?? null,
        );
    }

    /** The error every row failed with, as the exception of a run that is not worth reviewing. */
    public function toException(string $error): BatchGenerationException
    {
        $entry = $this->find($error);

        return BatchGenerationException::because($error, self::kind($entry), $entry['exception'] ?? null);
    }

    /** What the user reads below the title: the reason when there is one, or that there are several. */
    public function text(): string
    {
        $texts = array_unique(array_map(
            fn (array $entry): string => self::kind($entry)->text($entry['reason']),
            array_values($this->entries),
        ));

        return match (count($texts)) {
            0 => FailureReason::Other->text(),
            1 => $texts[0],
            default => (string) filament_solaris_trans('failure_reasons.mixed'),
        };
    }

    /** These reasons without the ones in `$other`. */
    public function except(self $other): self
    {
        return new self(array_diff_key($this->entries, $other->entries));
    }

    /**
     * Tell the developer what the user's text leaves out: an AI error without a
     * text of its own goes to the failure log, and one only an administrator can
     * fix is reported, whatever the log settings — once, not per row.
     */
    public function announce(string $actionName, ?string $runId): void
    {
        $context = ['action' => $actionName, 'run' => $runId];
        $unknown = [];
        $unavailable = null;

        foreach ($this->entries as $entry) {
            $kind = self::kind($entry);

            if ($kind === FailureReason::Unknown) {
                $unknown[$entry['exception'] ?? 'an unknown error'] ??= $entry['reason'];
            } elseif ($kind === FailureReason::Unavailable) {
                $unavailable ??= $entry['reason'];
            }
        }

        foreach ($unknown as $exception => $reason) {
            FailureLog::noUserFacingReason($exception, [...$context, 'message' => $reason]);
        }

        if ($unavailable !== null) {
            $run = $runId === null ? '' : ", run {$runId}";

            FailureLog::report(new RuntimeException("FilamentSolaris: the AI provider refused the calls of action [{$actionName}]{$run}: {$unavailable}"));
        }
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /** @return list<array{kind: string, exception: ?string, reason: string}> */
    public function toArray(): array
    {
        return array_values($this->entries);
    }

    /** @return array{kind: string, exception: ?string, reason: string}|null */
    private function find(string $reason): ?array
    {
        $reason = self::shorten($reason);

        return Arr::first($this->entries, fn (array $entry): bool => $entry['reason'] === $reason);
    }

    /** Whether adding `$new` would change nothing. */
    private function covers(self $new): bool
    {
        return count($this->merge($new)->entries) === count($this->entries);
    }

    private function merge(self $new): self
    {
        return self::distinct([...$this->entries, ...$new->entries]);
    }

    /** @param  array<array-key, array{kind: string, exception: ?string, reason: string}>  $entries */
    private static function distinct(array $entries): self
    {
        $distinct = [];
        $perKind = [];

        foreach ($entries as $entry) {
            $key = $entry['kind'].':'.$entry['reason'];

            if (isset($distinct[$key]) || ($perKind[$entry['kind']] ?? 0) >= self::LIMIT_PER_KIND) {
                continue;
            }

            $distinct[$key] = $entry;
            $perKind[$entry['kind']] = ($perKind[$entry['kind']] ?? 0) + 1;
        }

        return new self($distinct);
    }

    /** @param  array{kind: string, exception: ?string, reason: string}|null  $entry */
    private static function kind(?array $entry): FailureReason
    {
        return FailureReason::tryFrom($entry['kind'] ?? '') ?? FailureReason::Other;
    }

    /** Also as valid UTF-8, or the run's `meta` could not be saved. */
    private static function shorten(string $reason): string
    {
        return Str::substr(mb_scrub($reason), 0, self::REASON_LENGTH);
    }
}
