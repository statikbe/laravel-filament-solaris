<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Files\File;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Statikbe\FilamentSolaris\Support\AiCallDescriptor;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Statikbe\FilamentSolaris\Support\HandlerInvocations;
use Statikbe\FilamentSolaris\Testing\Concerns\RepliesWithCannedResponses;

/**
 * Fake for {@see AiGenerateAction} (and subclasses), inline and on the sync
 * queue. Answers the action's AI calls through laravel/ai's fake, so the real
 * prompt building, retries, events and write-back run.
 *
 * Each call is recorded with the action name, user input and rows from the
 * call's {@see AiCallDescriptor}, and the call's attachments.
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

    protected function activated(): void
    {
        $this->fakeReviewFilesDisk();
    }

    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $response = $this->nextResponseOrFailure();

        $call = AiCallContext::descriptor();

        $this->recordCall(
            $call->name ?? static::callerLabel(),
            is_array($response) ? $response : [],
            $call->userInput ?? [],
            $attachments->values()->all(),
            $call->rows ?? [],
        );

        return $this->answer($response);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $userInput
     * @param  array<int, File>  $attachments
     * @param  array<int, array<string, mixed>|Model>  $batch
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
     * @internal Record the exact value handed to the handler closure — a raw array on a
     * custom-schema single call, a RowResult per row, or an array of RowResults per
     * chunk or forModel() single call — so assertHandledWith reflects what the
     * handler actually received. Per-row / per-chunk rows are also collected for
     * assertRowsHandled. The action reports each invocation through
     * {@see HandlerInvocations}; {@see FakeRouter} passes it on here.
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
