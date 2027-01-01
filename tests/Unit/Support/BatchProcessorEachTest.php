<?php

use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Files\Base64Image;
use Statikbe\FilamentSolaris\Enums\FailureReason;
use Statikbe\FilamentSolaris\Support\Batch\BatchOutcome;
use Statikbe\FilamentSolaris\Support\Batch\BatchProcessor;
use Statikbe\FilamentSolaris\Support\Batch\BatchSink;
use Statikbe\FilamentSolaris\Support\Batch\FailedRecord;
use Statikbe\FilamentSolaris\Support\Batch\RowTerminal;
use Statikbe\FilamentSolaris\Support\Batch\Sinks\InMemoryBatchSink;

/**
 * A RowTerminal double for processEach(): records every writeRow() call as
 * [identifier, input, attrs, attachments] and the chunk hooks. Write terminal
 * (not run-wide) on purpose: processEach() must use positions regardless.
 */
function eachTerminal(): RowTerminal
{
    return new class implements RowTerminal
    {
        /** @var array<int, array{0: mixed, 1: mixed, 2: array<string, mixed>, 3: array<int, mixed>}> */
        public array $writes = [];

        /** @var array<int, array<int, mixed>> */
        public array $commitChunkCalls = [];

        /** @var array<int, array<int, mixed>> */
        public array $afterChunkCalls = [];

        public function writeRow(mixed $identifier, array|Model|null $input, array $attrs, array $attachments = [], array $metadata = []): mixed
        {
            $this->writes[] = [$identifier, $input, $attrs, $attachments];

            return 'produced:'.$identifier;
        }

        public function afterRow(mixed $produced): void {}

        public function commitChunk(array $produced): void
        {
            $this->commitChunkCalls[] = $produced;
        }

        public function failurePrefix(): string
        {
            return 'write error: ';
        }

        public function usesRunWideIdentifiers(): bool
        {
            return false;
        }

        public function afterChunk(array $produced): void
        {
            $this->afterChunkCalls[] = $produced;
        }
    };
}

function eachProcessor(RowTerminal $terminal, BatchSink $sink): BatchProcessor
{
    return new BatchProcessor(
        identifierKey: '_index',
        generateResponse: fn () => throw new LogicException('batched path must not be used'),
        terminal: $terminal,
        sink: $sink,
    );
}

it('makes one call per row with run-wide positions', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;
    $calls = [];

    eachProcessor($terminal, $sink)->processEach(
        [['n' => 'a'], ['n' => 'b'], ['n' => 'c']],
        fn (array|Model $row): array => [],
        function (array|Model $row, array $rowFiles) use (&$calls): array {
            $calls[] = $row;

            return ['out' => strtoupper($row['n'])];
        },
        startOffset: 10,
    );

    expect($calls)->toBe([['n' => 'a'], ['n' => 'b'], ['n' => 'c']])
        ->and(array_column($terminal->writes, 0))->toBe([10, 11, 12])
        ->and(array_column($terminal->writes, 1))->toBe([['n' => 'a'], ['n' => 'b'], ['n' => 'c']])
        ->and(array_column($terminal->writes, 2))->toBe([['out' => 'A'], ['out' => 'B'], ['out' => 'C']])
        ->and($terminal->commitChunkCalls)->toBe([['produced:10'], ['produced:11'], ['produced:12']])
        ->and($terminal->afterChunkCalls)->toBe([['produced:10'], ['produced:11'], ['produced:12']])
        ->and($sink->succeeded())->toBe(3)
        ->and($sink->failures())->toBe([]);
});

it('fails only the row whose attachments throw and skips its call', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;
    $calls = [];

    eachProcessor($terminal, $sink)->processEach(
        [['n' => 'a'], ['n' => 'b'], ['n' => 'c']],
        function (array|Model $row): array {
            if ($row['n'] === 'b') {
                throw new RuntimeException('file missing');
            }

            return [];
        },
        function (array|Model $row, array $rowFiles) use (&$calls): array {
            $calls[] = $row['n'];

            return ['ok' => true];
        },
    );

    expect($calls)->toBe(['a', 'c'])
        ->and(array_column($terminal->writes, 0))->toBe([0, 2])
        ->and($sink->succeeded())->toBe(2)
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0])->toEqual(new FailedRecord(1, 'attachments error: file missing', ['n' => 'b'], isError: true));
});

it('fails only the row whose call throws', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;

    eachProcessor($terminal, $sink)->processEach(
        [['n' => 'a'], ['n' => 'b']],
        fn (array|Model $row): array => [],
        function (array|Model $row, array $rowFiles): array {
            if ($row['n'] === 'a') {
                throw new RuntimeException('boom');
            }

            return ['ok' => true];
        },
    );

    expect(array_column($terminal->writes, 0))->toBe([1])
        ->and($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toEqual([new FailedRecord(0, 'AI call error: boom', ['n' => 'a'], true, FailureReason::Unknown, RuntimeException::class)]);
});

it('fails the row whose call returns a non-array', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;

    eachProcessor($terminal, $sink)->processEach(
        [['n' => 'a']],
        fn (array|Model $row): array => [],
        fn (array|Model $row, array $rowFiles): mixed => 'not json',
    );

    expect($terminal->writes)->toBe([])
        ->and($sink->succeeded())->toBe(0)
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->identifier)->toBe(0)
        ->and($sink->failures()[0]->reason)->toStartWith('AI call error: ');
});

it('treats an empty array response as a valid result', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;

    eachProcessor($terminal, $sink)->processEach(
        [['n' => 'a']],
        fn (array|Model $row): array => [],
        fn (array|Model $row, array $rowFiles): array => [],
    );

    expect($terminal->writes)->toBe([[0, ['n' => 'a'], [], []]])
        ->and($sink->succeeded())->toBe(1)
        ->and($sink->failures())->toBe([]);
});

it('passes the row files to writeRow', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;
    $image = new Base64Image(base64_encode('png-bytes'), 'image/png');
    $seen = [];

    eachProcessor($terminal, $sink)->processEach(
        [['n' => 'a'], ['n' => 'b']],
        fn (array|Model $row): array => $row['n'] === 'a' ? [$image] : [],
        function (array|Model $row, array $rowFiles) use (&$seen): array {
            $seen[] = $rowFiles;

            return ['ok' => true];
        },
    );

    expect($seen)->toBe([[$image], []])
        ->and($terminal->writes[0][3])->toBe([$image])
        ->and($terminal->writes[1][3])->toBe([]);
});

it('records one outcome per row', function () {
    $sink = new class implements BatchSink
    {
        /** @var array<int, BatchOutcome> */
        public array $outcomes = [];

        public function record(BatchOutcome $outcome): void
        {
            $this->outcomes[] = $outcome;
        }
    };

    eachProcessor(eachTerminal(), $sink)->processEach(
        [['n' => 'a'], ['n' => 'b'], ['n' => 'c']],
        fn (array|Model $row): array => [],
        function (array|Model $row, array $rowFiles): array {
            if ($row['n'] === 'b') {
                throw new RuntimeException('boom');
            }

            return ['ok' => true];
        },
    );

    $outcomes = $sink->outcomes;

    expect($outcomes)->toHaveCount(3)
        ->and(array_map(fn (BatchOutcome $o) => $o->succeeded, $outcomes))->toBe([1, 0, 1])
        ->and(array_map(fn (BatchOutcome $o) => count($o->failures), $outcomes))->toBe([0, 1, 0]);
});

it('fails the row whose call returns a non-empty JSON list', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;

    eachProcessor($terminal, $sink)->processEach(
        [['n' => 'a']],
        fn (array|Model $row): array => [],
        fn (array|Model $row, array $rowFiles): array => [['out' => 'A'], ['out' => 'B']],
    );

    expect($terminal->writes)->toBe([])
        ->and($sink->succeeded())->toBe(0)
        ->and($sink->failures())->toHaveCount(1)
        ->and($sink->failures()[0]->identifier)->toBe(0)
        ->and($sink->failures()[0]->reason)->toBe('AI call error: expected a JSON object, got a JSON list');
});

it('renders each prompt outside the guarded call so a prompt bug propagates', function () {
    $terminal = eachTerminal();
    $sink = new InMemoryBatchSink;
    $prompts = [];

    expect(function () use ($terminal, $sink, &$prompts): void {
        eachProcessor($terminal, $sink)->processEach(
            [['n' => 'a'], ['n' => 'b'], ['n' => 'c']],
            fn (array|Model $row): array => [],
            function (array|Model $row, array $rowFiles, mixed $prompt) use (&$prompts): array {
                $prompts[] = $prompt;

                return ['ok' => true];
            },
            renderPrompt: fn (array|Model $row): string => $row['n'] === 'b'
                ? throw new RuntimeException('bad prompt')
                : 'prompt-'.$row['n'],
        );
    })->toThrow(RuntimeException::class, 'bad prompt');

    expect($prompts)->toBe(['prompt-a'])
        ->and($sink->failures())->toBe([]);
});
