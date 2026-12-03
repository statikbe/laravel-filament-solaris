<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Files\File;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Testing\Concerns\RepliesWithCannedResponses;

/**
 * Fake for {@see AiGenerateAction} (and subclasses), inline and on the sync
 * queue. Answers the action's AI calls through laravel/ai's fake, so the real
 * prompt building, retries, events and write-back run.
 *
 * Each call is recorded with the user input and rows read back from the prompt
 * (`## User context`, `## Records` / `## Record`) and the call's attachments.
 */
class AiGenerateActionFake extends SolarisFake
{
    use RepliesWithCannedResponses;

    protected bool $handlerCalled = false;

    protected mixed $handlerPayload = null;

    /** @var array<int, RowResult> */
    protected array $handledRows = [];

    public static function callerClass(): string
    {
        return AiGenerateAction::class;
    }

    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $response = $this->nextResponseOrFailure();

        $this->recordCall(
            static::callerLabel(),
            is_array($response) ? $response : [],
            self::jsonBlock($prompt, 'User context') ?? [],
            $attachments->values()->all(),
            self::promptRows($prompt),
        );

        return $this->answer($response);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $userInput
     * @param  array<int, File>  $attachments
     * @param  array<int, array<string, mixed>>  $batch
     */
    public function recordCall(string $actionName, array $data, array $userInput = [], array $attachments = [], array $batch = []): void
    {
        $this->record([
            'name' => $actionName,
            'data' => $data,
            'userInput' => $userInput,
            'attachments' => $attachments,
            'batch' => $batch,
        ]);
    }

    /**
     * The rows the prompt sends: the `## Records` list of a batched call (with
     * their identifier), the one `## Record` of a one-call-per-row call, else none.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function promptRows(string $prompt): array
    {
        $records = self::jsonBlock($prompt, 'Records');

        if ($records !== null) {
            return array_values($records);
        }

        $record = self::jsonBlock($prompt, 'Record');

        return $record === null ? [] : [$record];
    }

    /**
     * The decoded JSON of the prompt's `## {$heading}` block, if any.
     *
     * @return array<int|string, mixed>|null
     */
    protected static function jsonBlock(string $prompt, string $heading): ?array
    {
        if (preg_match('/^## '.preg_quote($heading, '/')."\n```json\n(.*?)\n```/ms", $prompt, $match) !== 1) {
            return null;
        }

        $decoded = json_decode($match[1], true);

        return is_array($decoded) ? $decoded : null;
    }

    public function assertCalled(): void
    {
        Assert::assertNotEmpty($this->calls, 'Expected an AiGenerateAction to be called, but none was.');
    }

    public function assertNotCalled(): void
    {
        Assert::assertEmpty($this->calls, 'Expected no AiGenerateAction call, but '.count($this->calls).' were recorded.');
    }

    public function assertCalledTimes(int $count): void
    {
        Assert::assertCount($count, $this->calls, "Expected {$count} AiGenerateAction calls, got ".count($this->calls).'.');
    }

    /**
     * Assert that at least one recorded call's $userInput satisfies the callback.
     *
     * @param  Closure(array<string, mixed>): bool  $callback
     */
    public function assertCalledWithUserInput(Closure $callback): void
    {
        Assert::assertNotEmpty($this->calls, 'Expected an AiGenerateAction call with userInput, but none was recorded.');

        foreach ($this->calls as $call) {
            if ($callback($call['userInput']) === true) {
                return;
            }
        }

        Assert::fail('No AiGenerateAction call matched the userInput callback.');
    }

    /**
     * Assert that at least one recorded call's $attachments satisfies the callback.
     *
     * @param  Closure(array<int, File>): bool  $callback
     */
    public function assertCalledWithAttachments(Closure $callback): void
    {
        Assert::assertNotEmpty($this->calls, 'Expected an AiGenerateAction to be called, but none was.');

        foreach ($this->calls as $call) {
            if ($callback($call['attachments']) === true) {
                return;
            }
        }

        Assert::fail('No AiGenerateAction call matched the attachments callback.');
    }

    /**
     * Assert that at least one recorded call's $batch satisfies the callback.
     *
     * @param  Closure(array<int, array<string, mixed>>): bool  $callback
     */
    public function assertCalledWithBatch(Closure $callback): void
    {
        Assert::assertNotEmpty($this->calls, 'Expected an AiGenerateAction to be called, but none was.');

        foreach ($this->calls as $call) {
            if ($callback($call['batch']) === true) {
                return;
            }
        }

        Assert::fail('No AiGenerateAction call matched the batch callback.');
    }

    /**
     * Record the exact value handed to the handler closure — a raw array on a
     * custom-schema single call, a RowResult per row, or an array of RowResults per
     * chunk or forModel() single call — so assertHandledWith reflects what the
     * handler actually received. Per-row / per-chunk rows are also collected for
     * assertRowsHandled.
     */
    public function recordHandlerCall(mixed $payload): void
    {
        $this->handlerCalled = true;
        $this->handlerPayload = $payload;

        if ($payload instanceof RowResult) {
            $this->handledRows[] = $payload;

            return;
        }

        if (is_array($payload) && $payload !== [] && array_filter($payload, fn (mixed $row): bool => ! $row instanceof RowResult) === []) {
            array_push($this->handledRows, ...array_values($payload));
        }
    }

    /**
     * Assert a per-row (->handleUsing() with ->sourceRecords()) or per-chunk
     * (->handleChunkUsing()) handler Closure received rows, and inspect every
     * RowResult in order. Class handlers are not recorded.
     *
     * @param  Closure(array<int, RowResult>): mixed  $callback
     */
    public function assertRowsHandled(Closure $callback): void
    {
        Assert::assertNotEmpty(
            $this->handledRows,
            'Expected a per-row or per-chunk handler closure to receive rows, but none did.',
        );

        $callback($this->handledRows);
    }

    /**
     * Assert the ->handleUsing() handler ran, and inspect the exact value it
     * received (raw array in custom-schema mode, RowResult[] in forModel mode).
     * Fails if no handler ran — e.g. on a ->createRecords()/->updateRecords() run.
     */
    public function assertHandledWith(Closure $callback): void
    {
        Assert::assertTrue(
            $this->handlerCalled,
            'Expected the ->handleUsing() handler to run, but it did not (->createRecords()/->updateRecords() do not invoke a handler).',
        );

        $callback($this->handlerPayload);
    }
}
