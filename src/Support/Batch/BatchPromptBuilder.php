<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Support\ModelSchemaResolver;
use Statikbe\FilamentSolaris\Support\UserInputUploads;

/**
 * Filament-free per-batch prompt assembly for the records loop: resolves the
 * instruction (string, View, or plain closure receiving the context rows +
 * userInput), then appends the `## User context`, `## Records`, and
 * `## Instructions` blocks with the synthetic identifier the AI echoes back.
 *
 * The action pre-wraps any Filament-DI instruction closure into a plain
 * `fn(array $rows, array $userInput)` before handing it here, so this stays free
 * of Filament's evaluate(). Reused by the inline batch path and the queued
 * dispatch render.
 */
class BatchPromptBuilder
{
    /** A refine turn's identifier: the staged row id, echoed back by the AI (spec 59). */
    public const ROW_KEY = '_row';

    /** A refine turn record's review comment. */
    public const COMMENT_KEY = '_comment';

    /** A refine turn record's input row (what it was generated from). */
    public const INPUT_KEY = '_input';

    /** A refine turn record's failure reason, for a row that failed. */
    public const REASON_KEY = '_reason';

    /** A refine turn record's fields the reviewer set by hand (spec 63): the AI must keep them. */
    public const EDITED_KEY = '_edited';

    /**
     * @param  array<string>  $promptContextColumns  whitelist of columns sent into the ## Records block (default: all attributes minus auto-exclusions)
     */
    public function __construct(
        private string $identifierKey,
        private array $promptContextColumns = [],
    ) {}

    /**
     * @param  string|View|Closure(array<int, array<string, mixed>>, array<string, mixed>): (string|View)  $instruction
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @param  array<string, mixed>  $userInput
     */
    public function build(string|View|Closure $instruction, array $batch, array $userInput): string
    {
        return $this->buildWithRows($instruction, $batch, $userInput)[0];
    }

    /**
     * {@see build()}, plus the enriched rows of its `## Records` block (see {@see enrich()}).
     *
     * @param  string|View|Closure(array<int, array<string, mixed>>, array<string, mixed>): (string|View)  $instruction
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @param  array<string, mixed>  $userInput
     * @return array{0: string, 1: array<int, array<string, mixed>>}
     */
    public function buildWithRows(string|View|Closure $instruction, array $batch, array $userInput): array
    {
        if ($instruction instanceof Closure) {
            // Same filtered view the AI gets in the ## Records block
            // (promptContextColumns + auto-exclusions), without the synthetic
            // identifier key — so a closure echoing $rows can't leak columns the
            // dev deliberately withheld via ->promptContextColumns().
            $rows = array_map(fn ($row): array => $this->contextForRow($row), array_values($batch));
            $instruction = $instruction($rows, $userInput);
        }

        if ($instruction instanceof View) {
            $instruction = $instruction->render();
        }

        [, $rows] = $this->enrich($batch);

        $instruction = (string) $instruction;
        $instruction = self::appendUserContext($instruction, $userInput);
        $instruction = $this->appendRecordsBlock($instruction, $rows);

        return [$this->appendBatchInstructions($instruction), $rows];
    }

    /**
     * One-call-per-row prompt: same instruction/user-context handling as build(),
     * then a `## Record` block with the row's context columns. No identifier and no
     * batch/`failed[]` instructions: the response is the row's own structured output.
     * A closure instruction receives a one-element filtered `$rows` list.
     *
     * @param  string|View|Closure(array<int, array<string, mixed>>, array<string, mixed>): (string|View)  $instruction
     * @param  array<string, mixed>|Model  $row
     * @param  array<string, mixed>  $userInput
     */
    public function buildSingle(string|View|Closure $instruction, array|Model $row, array $userInput): string
    {
        $context = $this->contextForRow($row);

        if ($instruction instanceof Closure) {
            $instruction = $instruction([$context], $userInput);
        }

        if ($instruction instanceof View) {
            $instruction = $instruction->render();
        }

        $instruction = self::appendUserContext((string) $instruction, $userInput);
        $json = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return trim($instruction)."\n\n## Record\n```json\n{$json}\n```";
    }

    /**
     * Enrich a batch into the keyed rows the AI sees: each context row plus its
     * identifier (positional `_index`, or the model key for updates). A batch's
     * keys are its rows' positions in the chunk, so a chunk with rows left out
     * (the context-column guard, spec 62) keeps each row's own `_index`; the
     * rows come back as a list either way.
     *
     * @param  array<int, array<string, mixed>|Model>  $batch
     * @return array{0: string, 1: array<int, array<string, mixed>>}
     */
    public function enrich(array $batch): array
    {
        if ($this->identifierKey !== '_index') {
            // updateRecords: PK echo. Source rows are always Models (validated upstream).
            $rows = array_map(function ($row): array {
                assert($row instanceof Model);
                $attrs = $this->contextForRow($row);
                $attrs[$this->identifierKey] = $row->getKey();

                return $attrs;
            }, array_values($batch));

            return [$this->identifierKey, $rows];
        }

        $rows = [];
        foreach ($batch as $index => $row) {
            $attrs = $this->contextForRow($row);
            $attrs[$this->identifierKey] = $index;
            $rows[] = $attrs;
        }

        return [$this->identifierKey, $rows];
    }

    /**
     * Assemble the from-scratch (seed) prompt for a forModel single call: base
     * instruction (string, View, or plain closure receiving $userInput) + "Generate
     * N records" + ## User context + the single-call ## Instructions block.
     *
     * @param  string|View|Closure(array<string, mixed>): (string|View)  $instruction
     * @param  array<string, mixed>  $userInput
     */
    public static function fromScratch(string|View|Closure $instruction, int $count, array $userInput): string
    {
        return self::withoutSourceRows(
            $instruction,
            "Generate {$count} records.",
            'Return generated records in the `records` array.',
            $userInput,
        );
    }

    /**
     * The prompt of an extraction ({@see Rows::extract()}): like {@see fromScratch()},
     * but it asks for every record in the input instead of a number of records.
     *
     * @param  string|View|Closure(array<string, mixed>): (string|View)  $instruction
     * @param  array<string, mixed>  $userInput
     */
    public static function fromExtraction(string|View|Closure $instruction, array $userInput): string
    {
        return self::withoutSourceRows(
            $instruction,
            '',
            "Return one entry in `records` for every record found in the input, in the order they appear.\n"
                .'Do not add records that are not in the input. Return an empty `records` array when there are none.',
            $userInput,
        );
    }

    /**
     * @param  string|View|Closure(array<string, mixed>): (string|View)  $instruction
     * @param  array<string, mixed>  $userInput
     */
    private static function withoutSourceRows(string|View|Closure $instruction, string $request, string $recordsInstruction, array $userInput): string
    {
        if ($instruction instanceof Closure) {
            $instruction = $instruction($userInput);
        }

        if ($instruction instanceof View) {
            $instruction = $instruction->render();
        }

        $instruction = trim((string) $instruction."\n\n".$request);
        $instruction = self::appendUserContext($instruction, $userInput);

        $boilerplate = <<<TXT
## Instructions
{$recordsInstruction}
For any input you cannot process (e.g., malformed line, ambiguous source data), add an entry to `failed` with an `identifier` describing the failed input (line number, source excerpt) and a short `reason`.
TXT;

        return trim($instruction)."\n\n".$boilerplate;
    }

    /**
     * The standing instructions of a refine turn (spec 59): the run's instruction
     * as staging resolved it, plus its `## User context` — without the batch
     * `## Records` / `## Instructions` blocks, which the turn message carries. A
     * closure gets the turn's context rows and the user input, or only the user
     * input on a from-scratch run (`$contextRows` null), as at staging.
     *
     * @param  array<int, array<string, mixed>>|null  $contextRows
     * @param  array<string, mixed>  $userInput
     */
    public static function refineInstruction(string|View|Closure $instruction, ?array $contextRows, array $userInput): string
    {
        if ($instruction instanceof Closure) {
            $instruction = $contextRows === null ? $instruction($userInput) : $instruction($contextRows, $userInput);
        }

        if ($instruction instanceof View) {
            $instruction = $instruction->render();
        }

        return self::appendUserContext(trim((string) $instruction), $userInput);
    }

    /**
     * The message of a refine turn (spec 59): the reviewer's general message,
     * the commented rows as a `## Records` block keyed by {@see ROW_KEY}, and the
     * instructions to revise and echo them in the batched `records` / `failed` shape.
     *
     * @param  array<int, array<string, mixed>>  $records  each with ROW_KEY, its proposed values and COMMENT_KEY (INPUT_KEY / REASON_KEY / EDITED_KEY when known)
     */
    public static function refineTurn(?string $message, array $records): string
    {
        $prompt = filled($message) ? "## Reviewer message\n".trim((string) $message) : '';
        $prompt = self::recordsBlock($prompt, $records);

        $row = self::ROW_KEY;
        $comment = self::COMMENT_KEY;
        $input = self::INPUT_KEY;
        $reason = self::REASON_KEY;
        $edited = self::EDITED_KEY;

        // Only when a sent record has hand edits (spec 63): other turns keep their prompt as it was.
        $hasEdits = array_filter($records, fn (array $record): bool => ($record[$edited] ?? []) !== []) !== [];
        $keep = $hasEdits ? "\nThe fields listed in `{$edited}` were set by the reviewer: keep their values unchanged." : '';
        $leaveOut = $hasEdits ? "`{$comment}`, `{$input}`, `{$reason}` and `{$edited}`" : "`{$comment}`, `{$input}` and `{$reason}`";

        $boilerplate = <<<TXT
## Instructions
You generated the records above earlier; a reviewer commented on each of them in `{$comment}`. `{$input}` is the input a record was generated from, `{$reason}` why an earlier attempt failed.{$keep}
Revise each record as its comment and the reviewer's message ask, and return it in `records` echoing the `{$row}` field unchanged, with all of its fields. Leave out {$leaveOut}.
For any record you cannot revise, add an entry to `failed` with the `identifier` set to the `{$row}` value and a short `reason` (max 200 chars).
TXT;

        return trim($prompt)."\n\n".$boilerplate;
    }

    /**
     * Append a `## User context` JSON block when the user-input modal yielded any
     * filled values. No-op for empty input. Uploads are left out: they reach the
     * AI as attachments. Shared with the single-call path.
     *
     * @param  array<string, mixed>  $userInput
     */
    public static function appendUserContext(string $instruction, array $userInput): string
    {
        $filtered = array_filter(UserInputUploads::without($userInput), static fn ($v): bool => filled($v));

        if ($filtered === []) {
            return $instruction;
        }

        $json = json_encode($filtered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return trim($instruction)."\n\n## User context\n```json\n{$json}\n```";
    }

    /**
     * The context-column guard (spec 62): with context columns set, a row that
     * has none of them ({@see contextForRow()} is empty) would reach the AI with
     * only its identifier, so it fails before the call with this reason. Null
     * without context columns, or when the row has at least one of them.
     *
     * @param  array<string, mixed>|Model  $row
     */
    public function missingContextReason(array|Model $row): ?string
    {
        if ($this->promptContextColumns === [] || $this->contextForRow($row) !== []) {
            return null;
        }

        return 'none of the prompt context columns ('.implode(', ', $this->promptContextColumns).') are in this row';
    }

    /**
     * The attributes of a row the prompt shows the AI: a model without its
     * auto-excluded columns, narrowed to the context columns when set.
     *
     * @param  array<string, mixed>|Model  $row
     * @return array<string, mixed>
     */
    public function contextForRow(array|Model $row): array
    {
        $attrs = $row instanceof Model ? $row->getAttributes() : $row;

        if ($row instanceof Model) {
            $excluded = (new ModelSchemaResolver)->autoExcludedColumns($row);
            $attrs = array_diff_key($attrs, array_flip($excluded));
        }

        if ($this->promptContextColumns !== []) {
            $attrs = array_intersect_key($attrs, array_flip($this->promptContextColumns));
        }

        return $attrs;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  the enriched rows
     */
    private function appendRecordsBlock(string $instruction, array $rows): string
    {
        return self::recordsBlock($instruction, $rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function recordsBlock(string $instruction, array $rows): string
    {
        $json = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return trim(trim($instruction)."\n\n## Records\n```json\n{$json}\n```");
    }

    private function appendBatchInstructions(string $instruction): string
    {
        $identifierKey = $this->identifierKey;

        $boilerplate = <<<TXT
## Instructions
For each record above, return an entry in `records` echoing the `{$identifierKey}` field unchanged with the processed fields.
For any record you cannot process, add an entry to `failed` with the `identifier` set to the `{$identifierKey}` value and a short `reason` (max 200 chars).
Preserve input order in the `records` array.
TXT;

        return trim($instruction)."\n\n".$boilerplate;
    }
}
