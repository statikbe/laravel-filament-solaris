<?php

namespace Statikbe\FilamentSolaris\Support\Batch\Sinks;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchResult;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchSink;
use Statikbe\FilamentSolaris\Support\Batch\CollectedResult;
use Statikbe\FilamentSolaris\Support\Batch\FailureReasons;
use Throwable;

/**
 * Persists each batch's outcome to the run row (atomic count increments — safe
 * for the concurrent jobs piece #3 brings) + bulk-inserts its failures and
 * discards as typed problem rows + its collected results as result rows. Holds
 * nothing in memory beyond the run id.
 */
final class DatabaseBatchSink implements BatchSink
{
    public function __construct(private string $runId) {}

    public function record(BatchOutcome $outcome): void
    {
        if ($outcome->succeeded > 0) {
            SolarisBatchRun::query()->whereKey($this->runId)->increment('succeeded', $outcome->succeeded);
        }

        $now = now();
        $problems = [];

        if ($outcome->failures !== []) {
            SolarisBatchRun::query()->whereKey($this->runId)->increment('failed', count($outcome->failures));
            foreach ($outcome->failures as $failure) {
                $problems[] = [
                    'batch_run_id' => $this->runId,
                    'type' => 'failure',
                    'identifier' => $failure->identifier === null ? null : (string) $failure->identifier,
                    'reason' => $failure->reason,
                    'is_error' => $failure->isError,
                    'input' => $this->encode($failure->input),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($outcome->discarded !== []) {
            SolarisBatchRun::query()->whereKey($this->runId)->increment('discarded', count($outcome->discarded));
            foreach ($outcome->discarded as $discard) {
                $problems[] = [
                    'batch_run_id' => $this->runId,
                    'type' => 'discard',
                    'identifier' => isset($discard->record['_index']) ? (string) $discard->record['_index'] : null,
                    'reason' => $discard->reason,
                    'is_error' => false,
                    'input' => $this->encode($discard->record),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        // Hook errors are informational: the write succeeded, so no counter moves.
        foreach ($outcome->hookErrors as $hookError) {
            $problems[] = [
                'batch_run_id' => $this->runId,
                'type' => 'hook_error',
                'identifier' => $hookError->identifier === null ? null : (string) $hookError->identifier,
                'reason' => $hookError->reason,
                'is_error' => true, // always a caught exception's message
                'input' => $this->encode($hookError->input),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($problems !== []) {
            SolarisBatchProblem::query()->insert($problems);
        }

        FailureReasons::record($this->runId, $outcome->failures);

        // Only touch the results table when there is something to store, so runs
        // without collection keep working before its migration has been run.
        if ($outcome->results !== []) {
            $this->storeResults($outcome->results, $now);
        }
    }

    /**
     * A failure to store results is reported and never fails the rows they belong
     * to. Each row is built on its own, so a result that can't be encoded (an
     * unmapped subject under an enforced morph map, an unencodable value) is
     * reported and skipped while the others are stored. The insert runs in its own
     * (nested) transaction — a SAVEPOINT when the job already runs inside one, as
     * on the sync queue — so a failed insert doesn't abort the outer transaction
     * on Postgres.
     *
     * @param  array<int, CollectedResult>  $results
     */
    private function storeResults(array $results, CarbonInterface $now): void
    {
        $rows = [];
        foreach ($results as $result) {
            try {
                $rows[] = [
                    'batch_run_id' => $this->runId,
                    'index' => $result->index,
                    'key' => $result->key,
                    'value' => $result->value === null ? null : json_encode($result->value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                    'subject_type' => $result->subject?->getMorphClass(),
                    'subject_id' => $result->subject === null ? null : (string) $result->subject->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($rows === []) {
            return;
        }

        try {
            $model = new SolarisBatchResult;
            $model->getConnection()->transaction(fn () => $model->newQuery()->insert($rows));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function encode(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode($value instanceof Model ? ['id' => $value->getKey()] : $value);
    }
}
