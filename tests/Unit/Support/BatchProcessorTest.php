<?php

use Illuminate\Database\Eloquent\Model;
use Statikbe\FilamentSolaris\Exceptions\RowRejected;
use Statikbe\FilamentSolaris\Support\Batch\BatchGenerationException;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchResponse;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/**
 * A RowTerminal test double: records every writeRow() call (identifier, input,
 * attrs) and every hook call in order. Optional closures make writeRow /
 * afterRow / afterChunk / commitChunk throw; $prefix and $runWide set the failure
 * prefix and run-wide identifier mode. writeRow() returns "produced:<identifier>".
 */
function recordingTerminal(
    ?Closure $onWrite = null,
    ?Closure $onAfterRow = null,
    ?Closure $onAfterChunk = null,
    ?Closure $onCommitChunk = null,
    string $prefix = 'write error: ',
    bool $runWide = false,
): RowTerminal {
    return new class($onWrite, $onAfterRow, $onAfterChunk, $onCommitChunk, $prefix, $runWide) implements RowTerminal
    {
        /** @var array<int, array{0: mixed, 1: mixed, 2: array<string, mixed>}> */
        public array $writes = [];

        /** @var array<int, mixed> */
        public array $afterRowCalls = [];

        /** @var array<int, array<int, mixed>> */
        public array $afterChunkCalls = [];

        /** @var array<int, string> */
        public array $events = [];

        /** @var array<int, array<int, mixed>> */
        public array $commitChunkCalls = [];

        public function __construct(
            private ?Closure $onWrite,
            private ?Closure $onAfterRow,
            private ?Closure $onAfterChunk,
            private ?Closure $onCommitChunk,
            private string $prefix,
            private bool $runWide,
        ) {}

        public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = [], array $metadata = []): mixed
        {
            if ($this->onWrite !== null) {
                ($this->onWrite)($identifier, $input, $attrs);
            }
            $this->writes[] = [$identifier, $input, $attrs];
            $this->events[] = 'write:'.$identifier;

            return 'produced:'.$identifier;
        }

        public function afterRow(mixed $produced): void
        {
            $this->afterRowCalls[] = $produced;
            $this->events[] = 'afterRow:'.$produced;
            if ($this->onAfterRow !== null) {
                ($this->onAfterRow)($produced);
            }
        }

        public function commitChunk(array $produced): void
        {
            $this->commitChunkCalls[] = $produced;
            if ($this->onCommitChunk !== null) {
                ($this->onCommitChunk)($produced);
            }
        }

        public function failurePrefix(): string
        {
            return $this->prefix;
        }

        public function usesRunWideIdentifiers(): bool
        {
            return $this->runWide;
        }

        public function afterChunk(array $produced): void
        {
            $this->afterChunkCalls[] = $produced;
            $this->events[] = 'afterChunk';
            if ($this->onAfterChunk !== null) {
                ($this->onAfterChunk)($produced);
            }
        }
    };
}

/**
 * Build a processor whose AI call returns the given canned responses (one per
 * batch, in order) and whose writes are recorded into $written.
 *
 * @param  array<int, array<string, mixed>>  $responses  raw {records, failed} arrays
 */
function makeProcessor(string $identifierKey, array $responses, array &$written, ?InMemoryBatchSink $sink = null): BatchProcessor
{
    $i = 0;

    return new BatchProcessor(
        identifierKey: $identifierKey,
        generateResponse: function () use (&$i, $responses): BatchResponse {
            return BatchResponse::fromArray($responses[$i++] ?? ['records' => [], 'failed' => []]);
        },
        terminal: recordingTerminal(function (mixed $identifier, mixed $input, array $attributes) use (&$written): void {
            $written[] = $attributes;
        }),
        sink: $sink ?? new InMemoryBatchSink,
    );
}

it('reconciles a happy-path batch and persists each matched record', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $processor = makeProcessor('_index', [[
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']],
        'failed' => [],
    ]], $written, $sink);

    $processor->process([['x' => 0], ['x' => 1]], 10);

    expect($sink->succeeded())->toBe(2)
        ->and($sink->failures())->toBe([])
        ->and($sink->discarded())->toBe([])
        ->and($written)->toBe([['name' => 'A'], ['name' => 'B']]);
});

it('records a write error as a FailedRecord without aborting the batch', function () {
    $sink = new InMemoryBatchSink;
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']],
            'failed' => [],
        ]),
        terminal: recordingTerminal(function (mixed $identifier, mixed $input, array $attributes): void {
            if (($attributes['name'] ?? null) === 'B') {
                throw new RuntimeException('boom');
            }
        }),
        sink: $sink,
    );

    $processor->process([['x' => 0], ['x' => 1]], 10);

    expect($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->identifier)->toBe(1)
        ->and($sink->failures()[0]->reason)->toStartWith('write error:');
});

it('counts input rows the AI never echoed as silent drops', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $processor = makeProcessor('_index', [[
        'records' => [['_index' => 0, 'name' => 'A']],
        'failed' => [],
    ]], $written, $sink);

    $processor->process([['x' => 0], ['x' => 1]], 10);

    expect($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->reason)->toBe('no response from AI');
});

it('discards a unmatched identifier and does not persist it', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $processor = makeProcessor('_index', [[
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 99, 'name' => 'ghost']],
        'failed' => [],
    ]], $written, $sink);

    $processor->process([['x' => 0]], 10);

    expect($sink->succeeded())->toBe(1)
        ->and($written)->toBe([['name' => 'A']])
        ->and($sink->discarded())->toHaveCount(1)
        ->and($sink->discarded()[0]->kind)->toBe('unmatched');
});

it('discards a re-echoed (duplicate) identifier, first wins', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $processor = makeProcessor('_index', [[
        'records' => [['_index' => 0, 'name' => 'A'], ['_index' => 0, 'name' => 'dup']],
        'failed' => [],
    ]], $written, $sink);

    $processor->process([['x' => 0]], 10);

    expect($written)->toBe([['name' => 'A']])
        ->and($sink->discarded())->toHaveCount(1)
        ->and($sink->discarded()[0]->kind)->toBe('duplicate');
});

it('matches identifiers echoed as strings (coercion)', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $processor = makeProcessor('_index', [[
        'records' => [['_index' => '0', 'name' => 'A']],
        'failed' => [],
    ]], $written, $sink);

    $processor->process([['x' => 0]], 10);

    expect($sink->succeeded())->toBe(1);
});

it('turns AI-reported failed entries into FailedRecords with their input', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $processor = makeProcessor('_index', [[
        'records' => [['_index' => 0, 'name' => 'A']],
        'failed' => [['identifier' => 1, 'reason' => 'bad row']],
    ]], $written, $sink);

    $processor->process([['x' => 'first'], ['x' => 'second']], 10);

    expect($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->identifier)->toBe(1)
        ->and($sink->failures()[0]->reason)->toBe('bad row')
        ->and($sink->failures()[0]->input)->toBe(['x' => 'second']);
});

it('echoes the primary key in updateRecords (PK) mode', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $one = (new SeedCategory)->forceFill(['id' => 1]);
    $two = (new SeedCategory)->forceFill(['id' => 2]);
    $processor = makeProcessor('id', [[
        'records' => [['id' => 1, 'slug' => 'a'], ['id' => 2, 'slug' => 'b']],
        'failed' => [],
    ]], $written, $sink);

    $processor->process([$one, $two], 10);

    expect($sink->succeeded())->toBe(2)
        ->and($written)->toBe([['slug' => 'a'], ['slug' => 'b']]);
});

it('chunks rows into batchSize-sized AI calls', function () {
    $sink = new InMemoryBatchSink;
    $written = [];
    $processor = makeProcessor('_index', [
        ['records' => [['_index' => 0, 'n' => 1], ['_index' => 1, 'n' => 2]], 'failed' => []],
        ['records' => [['_index' => 0, 'n' => 3], ['_index' => 1, 'n' => 4]], 'failed' => []],
        ['records' => [['_index' => 0, 'n' => 5]], 'failed' => []],
    ], $written, $sink);

    $processor->process([['x' => 1], ['x' => 2], ['x' => 3], ['x' => 4], ['x' => 5]], 2);

    expect($sink->succeeded())->toBe(5)
        ->and($written)->toHaveCount(5);
});

it('marks a whole batch failed when generateResponse throws BatchGenerationException, and continues', function () {
    $sink = new InMemoryBatchSink;
    $calls = 0;
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: function () use (&$calls): BatchResponse {
            $calls++;
            if ($calls === 1) {
                throw new BatchGenerationException('provider down');
            }

            return BatchResponse::fromArray(['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []]);
        },
        terminal: recordingTerminal(),
        sink: $sink,
    );

    $processor->process([['x' => 1], ['x' => 2], ['x' => 3]], 2);

    expect($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toHaveCount(2)
        ->and($sink->failures()[0]->reason)->toBe('provider down');
});

it('lets a non-BatchGenerationException throwable propagate (aborts the run)', function () {
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => throw new RuntimeException('genuine bug'),
        terminal: recordingTerminal(),
        sink: new InMemoryBatchSink,
    );

    expect(fn () => $processor->process([['x' => 1]], 10))
        ->toThrow(RuntimeException::class, 'genuine bug');
});

it('resolves a pk identifier from a plain array descriptor (worker path)', function () {
    $written = [];
    $processor = new BatchProcessor(
        identifierKey: 'id',
        generateResponse: fn (array $batch) => new BatchResponse(
            records: [['id' => 7, 'name' => 'Seven']],
            failed: [],
        ),
        terminal: recordingTerminal(function (mixed $identifier, mixed $row, array $attrs) use (&$written): void {
            $written[] = [$row, $attrs];
        }),
        sink: $sink = new InMemoryBatchSink,
    );

    // Worker carries descriptors as plain arrays, NOT Models.
    $processor->reconcile([['id' => 7]], new BatchResponse([['id' => 7, 'name' => 'Seven']], []));

    expect($written)->toHaveCount(1)
        ->and($written[0][0])->toBe(['id' => 7])
        ->and($written[0][1])->toBe(['name' => 'Seven']);
});

/**
 * @param  array<int, array<string, mixed>>  $records
 */
function hookProcessor(RowTerminal $terminal, array $records, InMemoryBatchSink $sink): BatchProcessor
{
    return new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => BatchResponse::fromArray(['records' => $records, 'failed' => []]),
        terminal: $terminal,
        sink: $sink,
    );
}

it('passes each written row to afterRow and the chunk to afterChunk once', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal();

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], $sink)
        ->process([['x' => 0], ['x' => 1]], 10);

    expect($terminal->afterRowCalls)->toBe(['produced:0', 'produced:1'])
        ->and($terminal->afterChunkCalls)->toBe([['produced:0', 'produced:1']])
        ->and($terminal->events)->toBe(['write:0', 'afterRow:produced:0', 'write:1', 'afterRow:produced:1', 'afterChunk'])
        ->and($sink->hookErrors())->toBe([]);
});

it('excludes rows whose write failed from afterChunk', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(function (mixed $identifier, mixed $input, array $attrs): void {
        if ($attrs['name'] === 'B') {
            throw new RuntimeException('boom');
        }
    });

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], $sink)
        ->process([['x' => 0], ['x' => 1]], 10);

    expect($terminal->afterRowCalls)->toBe(['produced:0'])
        ->and($terminal->afterChunkCalls)->toBe([['produced:0']])
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->reason)->toBe('write error: boom');
});

it('does not call afterChunk when no row was written', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal();

    hookProcessor($terminal, [], $sink)->process([['x' => 0]], 10);

    expect($terminal->afterChunkCalls)->toBe([])
        ->and($terminal->afterRowCalls)->toBe([]);
});

it('records a per-row hook error and keeps the row succeeded', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(onAfterRow: function (mixed $produced): void {
        if ($produced === 'produced:0') {
            throw new RuntimeException('nope');
        }
    });

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], $sink)
        ->process([['x' => 0], ['x' => 1]], 10);

    expect($sink->succeeded())->toBe(2)
        ->and($sink->failures())->toBe([])
        ->and($sink->hookErrors())->toHaveCount(1)
        ->and($sink->hookErrors()[0]->reason)->toBe('row hook error: nope')
        ->and($sink->hookErrors()[0]->identifier)->toBe(0)
        ->and($sink->hookErrors()[0]->input)->toBe(['x' => 0])
        ->and($terminal->afterChunkCalls)->toBe([['produced:0', 'produced:1']]);
});

it('records a chunk hook error once per written row', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(
        onWrite: function (mixed $identifier, mixed $input, array $attrs): void {
            if ($attrs['name'] === 'B') {
                throw new RuntimeException('boom');
            }
        },
        onAfterChunk: fn () => throw new RuntimeException('chunk down'),
    );

    hookProcessor($terminal, [
        ['_index' => 0, 'name' => 'A'],
        ['_index' => 1, 'name' => 'B'],
        ['_index' => 2, 'name' => 'C'],
    ], $sink)->process([['x' => 0], ['x' => 1], ['x' => 2]], 10);

    $errors = $sink->hookErrors();

    expect($sink->succeeded())->toBe(2)
        ->and($sink->failures())->toHaveCount(1)
        ->and($errors)->toHaveCount(2)
        ->and(array_map(fn ($e) => $e->identifier, $errors))->toBe([0, 2])
        ->and(array_map(fn ($e) => $e->reason, $errors))->toBe(['chunk hook error: chunk down', 'chunk hook error: chunk down'])
        ->and(array_map(fn ($e) => $e->input, $errors))->toBe([['x' => 0], ['x' => 2]]);
});

it('records both a row and a chunk hook error for the same row', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(
        onAfterRow: fn () => throw new RuntimeException('row down'),
        onAfterChunk: fn () => throw new RuntimeException('chunk down'),
    );

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A']], $sink)->process([['x' => 0]], 10);

    $errors = $sink->hookErrors();

    expect($sink->succeeded())->toBe(1)
        ->and($errors)->toHaveCount(2)
        ->and($errors[0]->identifier)->toBe(0)
        ->and($errors[0]->reason)->toBe('row hook error: row down')
        ->and($errors[1]->identifier)->toBe(0)
        ->and($errors[1]->reason)->toBe('chunk hook error: chunk down');
});

it('writeAll writes from-scratch records with input null and runs the hooks', function () {
    $terminal = recordingTerminal(function (mixed $identifier, mixed $input, array $attrs): void {
        if ($attrs['name'] === 'C') {
            throw new RuntimeException('boom');
        }
    });
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => throw new LogicException('writeAll must not call the AI'),
        terminal: $terminal,
        sink: new InMemoryBatchSink,
    );

    $outcome = $processor->writeAll(new BatchResponse(
        records: [['name' => 'A'], ['name' => 'B'], ['name' => 'C']],
        failed: [new FailedRecord('x', 'AI said no')],
    ));

    // The double records successful writes only; C threw before being recorded.
    expect($terminal->writes)->toBe([
        [0, null, ['name' => 'A']],
        [1, null, ['name' => 'B']],
    ])
        ->and($terminal->afterRowCalls)->toBe(['produced:0', 'produced:1'])
        ->and($terminal->afterChunkCalls)->toBe([['produced:0', 'produced:1']])
        ->and($outcome->succeeded)->toBe(2)
        ->and($outcome->failures)->toHaveCount(2)
        ->and($outcome->failures[0]->identifier)->toBe('x')
        ->and($outcome->failures[0]->reason)->toBe('AI said no')
        ->and($outcome->failures[1]->identifier)->toBe(2)
        ->and($outcome->failures[1]->reason)->toBe('write error: boom')
        ->and($outcome->failures[1]->input)->toBe(['name' => 'C'])
        ->and($outcome->hookErrors)->toBe([]);
});

it('writeAll takes the identifier from the record when present and strips it from attrs', function () {
    $terminal = recordingTerminal(onAfterRow: fn () => throw new RuntimeException('nope'));
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => throw new LogicException('unused'),
        terminal: $terminal,
        sink: new InMemoryBatchSink,
    );

    $outcome = $processor->writeAll(new BatchResponse(records: [['_index' => 5, 'name' => 'A']], failed: []));

    expect($terminal->writes)->toBe([[5, null, ['name' => 'A']]])
        ->and($outcome->succeeded)->toBe(1)
        ->and($outcome->hookErrors)->toHaveCount(1)
        ->and($outcome->hookErrors[0]->identifier)->toBe(5)
        ->and($outcome->hookErrors[0]->reason)->toBe('row hook error: nope')
        ->and($outcome->hookErrors[0]->input)->toBeNull();
});

it('fails every produced row when commitChunk throws', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(onCommitChunk: fn () => throw new RuntimeException('boom'), prefix: 'handler error: ');

    hookProcessor($terminal, [
        ['_index' => 0, 'name' => 'A'],
        ['_index' => 1, 'name' => 'B'],
        ['_index' => 2, 'name' => 'C'],
    ], $sink)->process([['x' => 0], ['x' => 1], ['x' => 2]], 10);

    $failures = $sink->failures();

    expect($sink->succeeded())->toBe(0)
        ->and($terminal->commitChunkCalls)->toBe([['produced:0', 'produced:1', 'produced:2']])
        ->and($terminal->afterChunkCalls)->toBe([])
        ->and($failures)->toHaveCount(3)
        ->and(array_map(fn ($f) => $f->identifier, $failures))->toBe([0, 1, 2])
        ->and(array_map(fn ($f) => $f->reason, $failures))->toBe(array_fill(0, 3, 'handler error: boom'))
        ->and(array_map(fn ($f) => $f->input, $failures))->toBe([['x' => 0], ['x' => 1], ['x' => 2]])
        ->and($sink->hookErrors())->toBe([]);
});

it('keeps AI failure reasons for rows that never reached commitChunk', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(onCommitChunk: fn () => throw new RuntimeException('boom'), prefix: 'handler error: ');
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => BatchResponse::fromArray([
            'records' => [['_index' => 0, 'name' => 'A']],
            'failed' => [['identifier' => 1, 'reason' => 'bad row']],
        ]),
        terminal: $terminal,
        sink: $sink,
    );

    $processor->process([['x' => 0], ['x' => 1], ['x' => 2]], 10);

    $reasons = [];
    foreach ($sink->failures() as $failure) {
        $reasons[$failure->identifier][] = $failure->reason;
    }
    ksort($reasons);

    expect($sink->succeeded())->toBe(0)
        ->and($terminal->commitChunkCalls)->toBe([['produced:0']])
        ->and($reasons)->toBe([
            0 => ['handler error: boom'],
            1 => ['bad row'],
            2 => ['no response from AI'],
        ]);
});

it('uses run-wide identifiers when the terminal asks for them', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(runWide: true);
    $responses = [
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 1, 'name' => 'D']], 'failed' => [['identifier' => 0, 'reason' => 'bad row']]],
        ['records' => [], 'failed' => []],
    ];
    $i = 0;
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: function () use (&$i, $responses): BatchResponse {
            return BatchResponse::fromArray($responses[$i++]);
        },
        terminal: $terminal,
        sink: $sink,
    );

    $processor->process([['x' => 0], ['x' => 1], ['x' => 2], ['x' => 3], ['x' => 4]], 2, 10);

    expect(array_column($terminal->writes, 0))->toBe([10, 11, 13])
        ->and($sink->failures())->toHaveCount(2)
        ->and($sink->failures()[0]->identifier)->toBe(12)
        ->and($sink->failures()[0]->reason)->toBe('bad row')
        ->and($sink->failures()[0]->input)->toBe(['x' => 2])
        ->and($sink->failures()[1]->identifier)->toBe(14)
        ->and($sink->failures()[1]->reason)->toBe('no response from AI');
});

it('uses run-wide identifiers for write, commit and AI-call failures', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(
        onWrite: function (mixed $identifier): void {
            if ($identifier === 11) {
                throw new RuntimeException('nope');
            }
        },
        onCommitChunk: function (array $produced): void {
            if ($produced === ['produced:12']) {
                throw new RuntimeException('boom');
            }
        },
        prefix: 'handler error: ',
        runWide: true,
    );
    $responses = [
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => []],
    ];
    $i = 0;
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: function () use (&$i, $responses): BatchResponse {
            if ($i === 2) {
                throw new BatchGenerationException('AI down');
            }

            return BatchResponse::fromArray($responses[$i++]);
        },
        terminal: $terminal,
        sink: $sink,
    );

    $processor->process([['x' => 0], ['x' => 1], ['x' => 2], ['x' => 3], ['x' => 4]], 2, 10);

    expect($sink->succeeded())->toBe(1)
        ->and(array_map(fn ($f) => [$f->identifier, $f->reason], $sink->failures()))->toBe([
            [11, 'handler error: nope'],
            [12, 'handler error: boom'],
            [13, 'no response from AI'],
            [14, 'AI down'],
        ]);
});

it('keeps chunk-local identifiers for write terminals', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal();
    $responses = [
        ['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], 'failed' => []],
        ['records' => [['_index' => 0, 'name' => 'C']], 'failed' => [['identifier' => 1, 'reason' => 'bad row']]],
    ];
    $i = 0;
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: function () use (&$i, $responses): BatchResponse {
            return BatchResponse::fromArray($responses[$i++]);
        },
        terminal: $terminal,
        sink: $sink,
    );

    $processor->process([['x' => 0], ['x' => 1], ['x' => 2], ['x' => 3]], 2, 10);

    expect(array_column($terminal->writes, 0))->toBe([0, 1, 0])
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->identifier)->toBe(1);
});

it('uses the terminal failure prefix for writeRow failures', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(
        onWrite: fn () => throw new RuntimeException('boom'),
        prefix: 'handler error: ',
    );

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A']], $sink)->process([['x' => 0]], 10);

    expect($sink->succeeded())->toBe(0)
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->reason)->toBe('handler error: boom')
        ->and($terminal->commitChunkCalls)->toBe([]);
});

it('writeAll uses the record position, not the echoed identifier, for run-wide terminals', function () {
    $terminal = recordingTerminal(runWide: true);
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => throw new LogicException('unused'),
        terminal: $terminal,
        sink: new InMemoryBatchSink,
    );

    $outcome = $processor->writeAll(new BatchResponse(
        records: [['_index' => 5, 'name' => 'A'], ['_index' => 5, 'name' => 'B']],
        failed: [],
    ));

    expect($terminal->writes)->toBe([
        [0, null, ['name' => 'A']],
        [1, null, ['name' => 'B']],
    ])
        ->and($outcome->succeeded)->toBe(2);
});

it('hands rows to a run-wide terminal in input order, not the AI response order', function () {
    $terminal = recordingTerminal(runWide: true);
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => BatchResponse::fromArray(['records' => [['_index' => 1, 'name' => 'B'], ['_index' => 0, 'name' => 'A']], 'failed' => []]),
        terminal: $terminal,
        sink: new InMemoryBatchSink,
    );

    $processor->process([['x' => 0], ['x' => 1]], 2);

    expect(array_column($terminal->writes, 0))->toBe([0, 1]);
});

it('keeps the AI response order for write terminals', function () {
    $terminal = recordingTerminal();
    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => BatchResponse::fromArray(['records' => [['_index' => 1, 'name' => 'B'], ['_index' => 0, 'name' => 'A']], 'failed' => []]),
        terminal: $terminal,
        sink: new InMemoryBatchSink,
    );

    $processor->process([['x' => 0], ['x' => 1]], 2);

    expect(array_column($terminal->writes, 0))->toBe([1, 0]);
});

// ── Row rejections (spec 62) ─────────────────────────────────────

it('fails a row rejected while writing with the reason as written, not an error', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(function (mixed $identifier): void {
        if ($identifier === 1) {
            throw RowRejected::because('A user with this email already exists.');
        }
    }, prefix: 'handler error: ');

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], $sink)
        ->process([['x' => 0], ['x' => 1]], 10);

    $failure = $sink->failures()[0];

    expect($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toHaveCount(1)
        ->and($failure->identifier)->toBe(1)
        ->and($failure->reason)->toBe('A user with this email already exists.')
        ->and($failure->isError)->toBeFalse()
        ->and($failure->input)->toBe(['x' => 1]);
});

it('keeps the prefix and the error flag for a plain exception while writing', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(fn () => throw new RuntimeException('boom'), prefix: 'handler error: ');

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A']], $sink)->process([['x' => 0]], 10);

    expect($sink->failures()[0]->reason)->toBe('handler error: boom')
        ->and($sink->failures()[0]->isError)->toBeTrue();
});

it('fails every produced row with the reason as written when commitChunk rejects', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(onCommitChunk: fn () => throw RowRejected::because('Duplicate batch.'), prefix: 'handler error: ');

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A'], ['_index' => 1, 'name' => 'B']], $sink)
        ->process([['x' => 0], ['x' => 1]], 10);

    expect($sink->succeeded())->toBe(0)
        ->and(array_map(fn ($f) => $f->reason, $sink->failures()))->toBe(['Duplicate batch.', 'Duplicate batch.'])
        ->and(array_map(fn ($f) => $f->isError, $sink->failures()))->toBe([false, false]);
});

it('keeps a rejection from an afterRow hook a hook error', function () {
    $sink = new InMemoryBatchSink;
    $terminal = recordingTerminal(onAfterRow: fn () => throw RowRejected::because('too late'));

    hookProcessor($terminal, [['_index' => 0, 'name' => 'A']], $sink)->process([['x' => 0]], 10);

    expect($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toBe([])
        ->and($sink->hookErrors()[0]->reason)->toBe('row hook error: too late');
});

// ── Pre-call row check: the context-column guard (spec 62) ───────

it('fails a row the precheck rejects before the AI call and sends only the others, keeping their identifiers', function () {
    $sink = new InMemoryBatchSink;
    $sent = [];
    $terminal = recordingTerminal();

    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: function (array $batch) use (&$sent): BatchResponse {
            $sent[] = $batch;

            return BatchResponse::fromArray(['records' => [['_index' => 0, 'name' => 'A'], ['_index' => 2, 'name' => 'C']], 'failed' => []]);
        },
        terminal: $terminal,
        sink: $sink,
        precheck: fn (array $row, int $position): ?string => isset($row['x']) ? null : "no x at {$position}",
    );

    $processor->process([['x' => 0], ['y' => 1], ['x' => 2]], 10);

    expect($sent)->toBe([[0 => ['x' => 0], 2 => ['x' => 2]]])
        ->and($sink->succeeded())->toBe(2)
        ->and(array_column($terminal->writes, 0))->toBe([0, 2])
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->identifier)->toBe(1)
        ->and($sink->failures()[0]->reason)->toBe('no x at 1')
        ->and($sink->failures()[0]->input)->toBe(['y' => 1])
        ->and($sink->failures()[0]->isError)->toBeFalse();
});

it('makes no AI call for a chunk whose rows all fail the precheck', function () {
    $sink = new InMemoryBatchSink;
    $calls = 0;

    $processor = new BatchProcessor(
        identifierKey: '_index',
        generateResponse: function (array $batch) use (&$calls): BatchResponse {
            $calls++;

            return BatchResponse::fromArray(['records' => array_map(fn (int $i): array => ['_index' => $i, 'name' => 'ok'], array_keys($batch)), 'failed' => []]);
        },
        terminal: recordingTerminal(runWide: true),
        sink: $sink,
        precheck: fn (array $row): ?string => isset($row['x']) ? null : 'no x',
    );

    $processor->process([['y' => 0], ['y' => 1], ['x' => 2]], 2);

    expect($calls)->toBe(1)
        ->and($sink->succeeded())->toBe(1)
        ->and(array_map(fn ($f) => $f->identifier, $sink->failures()))->toBe([0, 1]);
});

it('fails a row the precheck rejects before its files and call in one-call-per-row mode', function () {
    $sink = new InMemoryBatchSink;
    $calls = [];
    $files = [];

    (new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => throw new LogicException('batched path must not be used'),
        terminal: recordingTerminal(),
        sink: $sink,
        precheck: fn (array $row, int $position): ?string => isset($row['x']) ? null : "no x at {$position}",
    ))->processEach(
        [['x' => 0], ['y' => 1]],
        function (array $row) use (&$files): array {
            $files[] = $row;

            return [];
        },
        function (array $row) use (&$calls): array {
            $calls[] = $row;

            return ['name' => 'ok'];
        },
        startOffset: 5,
        renderPrompt: fn (array $row): string => isset($row['x']) ? 'prompt' : throw new LogicException('not rendered'),
    );

    expect($calls)->toBe([['x' => 0]])
        ->and($files)->toBe([['x' => 0]])
        ->and($sink->succeeded())->toBe(1)
        ->and($sink->failures()[0]->identifier)->toBe(6)
        ->and($sink->failures()[0]->reason)->toBe('no x at 1')
        ->and($sink->failures()[0]->isError)->toBeFalse();
});
