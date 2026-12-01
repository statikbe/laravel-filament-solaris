<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Laravel\Ai\Files\File;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Support\Batch\RowResult;
use Throwable;

class AiGenerateActionFake
{
    protected static ?self $instance = null;

    /** @var array<string, mixed> */
    protected array $response = [];

    /** @var array<int, array<string, mixed>|Throwable>|null */
    protected ?array $responseQueue = null;

    protected ?string $errorMessage = null;

    /** @var array<int, array{name: string, data: array<string, mixed>, userInput: array<string, mixed>, attachments: array<int, File>, batch: array<int, array<string, mixed>>}> */
    protected array $calls = [];

    protected bool $handlerCalled = false;

    protected mixed $handlerPayload = null;

    /** @var array<int, RowResult> */
    protected array $handledRows = [];

    /**
     * @param  array<string, mixed>  $response
     */
    public static function activate(array $response = []): static
    {
        static::$instance = new static;
        static::$instance->response = $response;

        return static::$instance;
    }

    /**
     * Activate the fake with a queue of responses, one consumed per call.
     * Throws when exhausted (catches a test bug — too few canned responses).
     * A Throwable entry is thrown for its call instead of answering — e.g. a
     * RateLimitedException to exercise AI-call retries.
     *
     * @param  array<int, array<string, mixed>|Throwable>  $responses
     */
    public static function fakeEach(array $responses): static
    {
        static::$instance = new static;
        static::$instance->responseQueue = $responses;

        return static::$instance;
    }

    public static function activateError(string $message = 'AI service error'): static
    {
        static::$instance = new static;
        static::$instance->errorMessage = $message;

        return static::$instance;
    }

    public static function reset(): void
    {
        static::$instance = null;
    }

    public static function isActive(): bool
    {
        return static::$instance !== null;
    }

    public static function getInstance(): self
    {
        if (static::$instance === null) {
            static::$instance = new self;
        }

        return static::$instance;
    }

    /**
     * The next canned response; a Throwable fakeEach() entry is thrown.
     *
     * @return array<string, mixed>
     */
    public function getResponse(): array
    {
        $response = $this->nextResponse();

        if ($response instanceof Throwable) {
            throw $response;
        }

        return $response;
    }

    /**
     * The next canned response, or the Throwable fakeEach() entry for this call
     * (returned, not thrown, so the caller can record the call first).
     *
     * @return array<string, mixed>|Throwable
     */
    public function nextResponse(): array|Throwable
    {
        if ($this->responseQueue === null) {
            return $this->response;
        }

        if ($this->responseQueue === []) {
            throw new AiGenerateActionFakeException('AiGenerateAction fakeEach queue exhausted — provide one canned response per AI call (one per batch in the records loop).');
        }

        return array_shift($this->responseQueue);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $userInput
     * @param  array<int, File>  $attachments
     * @param  array<int, array<string, mixed>>  $batch
     */
    public function recordCall(string $actionName, array $data, array $userInput = [], array $attachments = [], array $batch = []): void
    {
        $this->calls[] = [
            'name' => $actionName,
            'data' => $data,
            'userInput' => $userInput,
            'attachments' => $attachments,
            'batch' => $batch,
        ];
    }

    public function shouldSimulateError(): bool
    {
        return $this->errorMessage !== null;
    }

    public function getErrorMessage(): string
    {
        return $this->errorMessage ?? 'AI service error';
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
     * Record the exact value handed to the handler closure — a raw array in
     * custom-schema mode, a BatchResponse in forModel mode, a RowResult per row or
     * an array of RowResults per chunk — so assertHandledWith reflects what the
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
     * received (raw array in custom-schema mode, BatchResponse in forModel mode).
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
