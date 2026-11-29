<?php

use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Models\SolarisBatchProblem;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\BatchFailureReport;
use Statikbe\FilamentSolaris\Support\Batch\BatchReportFormat;

beforeEach(function () {
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        $migration = include $file;
        $migration->down();   // drop any table leaked by an earlier test (idempotent)
        $migration->up();
    }
});

afterEach(function () {
    foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
        (include $file)->down();
    }
});

function runWithProblems(): SolarisBatchRun
{
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Completed]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '7', 'reason' => 'boom', 'input' => ['name' => 'A']]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'discard', 'identifier' => null, 'reason' => 'dropped', 'input' => ['_index' => 9]]);

    return $run;
}

it('writes a CSV with a header and a row per problem', function () {
    $run = runWithProblems();
    $path = tempnam(sys_get_temp_dir(), 'rep').'.csv';

    (new BatchFailureReport)->write($run, BatchReportFormat::Csv, $path);

    $csv = file_get_contents($path);
    expect($csv)->toContain('identifier,type,reason,input')
        ->and($csv)->toContain('7,failure,boom')
        ->and($csv)->toContain('dropped');
    @unlink($path);
});

it('writes a readable XLSX', function () {
    $run = runWithProblems();
    $path = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';

    (new BatchFailureReport)->write($run, BatchReportFormat::Xlsx, $path);

    $reader = new XlsxReader;
    $reader->open($path);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }
    $reader->close();

    expect($rows[0])->toBe(['identifier', 'type', 'reason', 'input'])
        ->and($rows)->toHaveCount(3);
    @unlink($path);
});

it('only includes the given run\'s problems', function () {
    $run = runWithProblems();
    $other = SolarisBatchRun::create(['action_name' => 'y', 'status' => BatchRunStatus::Completed]);
    SolarisBatchProblem::create(['batch_run_id' => $other->id, 'type' => 'failure', 'reason' => 'nope', 'input' => null]);

    $path = tempnam(sys_get_temp_dir(), 'rep').'.csv';
    (new BatchFailureReport)->write($run, BatchReportFormat::Csv, $path);

    expect(file_get_contents($path))->not->toContain('nope');
    @unlink($path);
});

it('streams every problem across lazy() chunk boundaries', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Completed]);

    $now = now();
    $rows = [];
    foreach (range(1, 1001) as $i) {           // > lazy()'s default 1000 chunk
        $rows[] = ['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => (string) $i, 'reason' => "r{$i}", 'input' => null, 'created_at' => $now, 'updated_at' => $now];
    }
    SolarisBatchProblem::insert($rows);

    $path = tempnam(sys_get_temp_dir(), 'rep').'.csv';
    (new BatchFailureReport)->write($run, BatchReportFormat::Csv, $path);

    expect(count(file($path, FILE_SKIP_EMPTY_LINES)))->toBe(1002); // header + 1001 rows
    @unlink($path);
});

it('neutralizes CSV formula-injection in cell values', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Completed]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'failure', 'identifier' => '=cmd()', 'reason' => '@SUM(A1)', 'input' => null]);

    $path = tempnam(sys_get_temp_dir(), 'rep').'.csv';
    (new BatchFailureReport)->write($run, BatchReportFormat::Csv, $path);

    $csv = file_get_contents($path);
    expect($csv)->toContain("'=cmd()")        // leading quote → rendered as text
        ->and($csv)->toContain("'@SUM(A1)")
        ->and($csv)->not->toContain(',=cmd()'); // the raw unprefixed form is gone
    @unlink($path);
});

it('includes hook_error problems in the CSV report', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Completed]);
    SolarisBatchProblem::create(['batch_run_id' => $run->id, 'type' => 'hook_error', 'identifier' => '3', 'reason' => 'row hook error: boom', 'input' => null]);
    $path = tempnam(sys_get_temp_dir(), 'rep').'.csv';

    (new BatchFailureReport)->write($run, BatchReportFormat::Csv, $path);

    expect(file_get_contents($path))->toContain('hook_error')->and(file_get_contents($path))->toContain('row hook error: boom');
    @unlink($path);
});
