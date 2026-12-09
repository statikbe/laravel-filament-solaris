<?php

use Statikbe\FilamentSolaris\Support\Batch\BatchPromptBuilder;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

it('assembles base text + user context + records block + batch instructions', function () {
    $out = (new BatchPromptBuilder('_index'))->build(
        'Translate each row.',
        [['name' => 'Alice'], ['name' => 'Bob']],
        ['locale' => 'fr'],
    );

    expect($out)->toContain('Translate each row.')
        ->toContain('## User context')
        ->toContain('"locale": "fr"')
        ->toContain('## Records')
        ->toContain('"name": "Alice"')
        ->toContain('"_index": 0')
        ->toContain('"_index": 1')
        ->toContain('## Instructions')
        ->toContain('echoing the `_index`');
});

it('omits the user-context block when no input is filled', function () {
    $out = (new BatchPromptBuilder('_index'))->build('Do it.', [['x' => 1]], []);

    expect($out)->not->toContain('## User context')
        ->toContain('## Records');
});

it('invokes a closure instruction with the context rows and user input', function () {
    $seen = null;
    $out = (new BatchPromptBuilder('_index'))->build(
        function (array $rows, array $userInput) use (&$seen): string {
            $seen = [$rows, $userInput];

            return 'Process '.count($rows).' rows';
        },
        [['name' => 'A'], ['name' => 'B']],
        ['tone' => 'formal'],
    );

    expect($out)->toContain('Process 2 rows')
        ->and($seen)->toBe([[['name' => 'A'], ['name' => 'B']], ['tone' => 'formal']]);
});

it('restricts the ## Records block to promptContextColumns', function () {
    $out = (new BatchPromptBuilder('_index', promptContextColumns: ['name']))->build(
        'x',
        [['name' => 'Alice', 'secret' => 'hidden']],
        [],
    );

    expect($out)->toContain('"name": "Alice"')
        ->not->toContain('hidden');
});

it('enriches a batch with positional _index identifiers', function () {
    [$key, $rows] = (new BatchPromptBuilder('_index'))->enrich([['name' => 'A'], ['name' => 'B']]);

    expect($key)->toBe('_index')
        ->and($rows)->toBe([
            ['name' => 'A', '_index' => 0],
            ['name' => 'B', '_index' => 1],
        ]);
});

it('renders a single Record block without identifier or batch instructions', function () {
    $out = (new BatchPromptBuilder('_index'))->buildSingle('Check it.', ['name' => 'Alice'], ['locale' => 'fr']);

    expect($out)->toContain('Check it.')
        ->toContain('## User context')
        ->toContain("## Record\n")
        ->not->toContain('## Records')
        ->toContain('"name": "Alice"')
        ->not->toContain('_index')
        ->not->toContain('## Instructions')
        ->not->toContain('failed');
});

it('passes a one-element $rows to a closure instruction', function () {
    $seen = null;
    $out = (new BatchPromptBuilder('_index'))->buildSingle(
        function (array $rows, array $userInput) use (&$seen): string {
            $seen = [$rows, $userInput];

            return 'Process one';
        },
        ['name' => 'A'],
        ['tone' => 'formal'],
    );

    expect($out)->toContain('Process one')
        ->and($seen)->toBe([[['name' => 'A']], ['tone' => 'formal']]);
});

it('filters context columns in the Record block', function () {
    $out = (new BatchPromptBuilder('_index', promptContextColumns: ['name']))->buildSingle(
        'x',
        ['name' => 'Alice', 'secret' => 'hidden'],
        [],
    );

    expect($out)->toContain('"name": "Alice"')->not->toContain('hidden');
});

// ── Context-column guard (spec 62) ───────────────────────────────

it('gives no context reason without context columns', function () {
    expect((new BatchPromptBuilder('_index'))->missingContextReason(['other' => 1]))->toBeNull()
        ->and((new BatchPromptBuilder('_index'))->missingContextReason([]))->toBeNull();
});

it('gives no context reason when a row has at least one of the context columns', function () {
    $builder = new BatchPromptBuilder('_index', ['name', 'email']);

    expect($builder->missingContextReason(['name' => 'Ann', 'other' => 1]))->toBeNull()
        ->and($builder->missingContextReason(['email' => null]))->toBeNull();
});

it('names the context columns when a row has none of them', function () {
    expect((new BatchPromptBuilder('_index', ['name', 'email']))->missingContextReason(['other' => 1]))
        ->toBe('none of the prompt context columns (name, email) are in this row');
});

it('checks a model row after its auto-excluded columns are dropped', function () {
    $model = new SeedCategory;
    $model->setRawAttributes(['id' => 1, 'name' => 'Tech', 'created_at' => '2026-01-01']);

    expect((new BatchPromptBuilder('id', ['name']))->missingContextReason($model))->toBeNull()
        ->and((new BatchPromptBuilder('id', ['id', 'created_at']))->missingContextReason($model))
        ->toBe('none of the prompt context columns (id, created_at) are in this row');
});

it('keeps the chunk positions of a batch with gaps as its _index identifiers, as a JSON list', function () {
    [$instruction, $rows] = (new BatchPromptBuilder('_index'))->buildWithRows('Do it.', [0 => ['n' => 'a'], 2 => ['n' => 'c']], []);

    expect($rows)->toBe([['n' => 'a', '_index' => 0], ['n' => 'c', '_index' => 2]])
        ->and($instruction)->toContain("## Records\n```json\n[");
});

it('sends the model rows of a batch with gaps as a JSON list, and a closure a list of rows', function () {
    $a = new SeedCategory;
    $a->setRawAttributes(['id' => 1, 'name' => 'A']);
    $c = new SeedCategory;
    $c->setRawAttributes(['id' => 3, 'name' => 'C']);
    $seen = null;

    [$instruction, $rows] = (new BatchPromptBuilder('id'))->buildWithRows(function (array $rows) use (&$seen): string {
        $seen = $rows;

        return 'Do it.';
    }, [0 => $a, 2 => $c], []);

    expect($rows)->toBe([['name' => 'A', 'id' => 1], ['name' => 'C', 'id' => 3]])
        ->and($seen)->toBe([['name' => 'A'], ['name' => 'C']])
        ->and($instruction)->toContain("## Records\n```json\n[");
});
