<?php

namespace Statikbe\FilamentSolaris\Testing\Concerns;

use Laravel\Ai\Exceptions\AiException;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFakeException;
use Statikbe\FilamentSolaris\Testing\SolarisFake;
use Throwable;

/**
 * Canned structured replies for a {@see SolarisFake}:
 * one response for every call, a queue consumed one entry per AI call (retries
 * included), or a simulated error. A Throwable entry and the simulated error are
 * thrown from the reply, so the real retry, failover and error handling run.
 *
 * The reply is what the real call returns: the `{records: [...], failed: [...]}`
 * envelope for a batched or from-scratch call, the row's own object for a
 * one-call-per-row call, the structured object for a single call.
 */
trait RepliesWithCannedResponses
{
    /** @var array<string, mixed> */
    protected array $response = [];

    /** @var array<int, array<string, mixed>|Throwable>|null */
    protected ?array $responseQueue = null;

    protected ?string $errorMessage = null;

    /** Set when a call found the fakeEach() queue empty; reported on reset. */
    protected ?string $exhausted = null;

    /**
     * @param  array<string, mixed>  $response
     */
    public static function activate(array $response = []): static
    {
        $fake = parent::activate();
        $fake->response = $response;

        return $fake;
    }

    /**
     * One canned response per AI call, consumed in order (a retried call takes
     * the next one). A Throwable entry is thrown for its call. Running out
     * throws {@see AiGenerateActionFakeException} from the call.
     *
     * @param  array<int, array<string, mixed>|Throwable>  $responses
     */
    public static function fakeEach(array $responses): static
    {
        $fake = parent::activate();
        $fake->responseQueue = array_values($responses);

        return $fake;
    }

    /**
     * Every AI call fails with an AiException carrying the message.
     */
    public static function activateError(string $message = 'AI service error'): static
    {
        $fake = parent::activate();
        $fake->errorMessage = $message;

        return $fake;
    }

    public function shouldSimulateError(): bool
    {
        return $this->errorMessage !== null;
    }

    public function getErrorMessage(): string
    {
        return $this->errorMessage ?? 'AI service error';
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
            throw new AiGenerateActionFakeException(static::callerLabel().' fakeEach queue exhausted — provide one canned response per AI call (one per batch in the records loop, one per retry).');
        }

        return array_shift($this->responseQueue);
    }

    /**
     * The next response. An exhausted queue becomes this call's failure (the
     * real code handles it like a provider error) and is remembered, so the
     * test still fails when the fake is reset.
     *
     * @return array<string, mixed>|Throwable
     */
    protected function nextResponseOrFailure(): array|Throwable
    {
        try {
            return $this->nextResponse();
        } catch (AiGenerateActionFakeException $e) {
            $this->exhausted = $e->getMessage();

            return $e;
        }
    }

    public function misuse(): ?string
    {
        return $this->exhausted;
    }

    /**
     * The reply for a recorded call: the response, or throw the Throwable entry
     * or the simulated error.
     *
     * @param  array<string, mixed>|Throwable  $response
     * @return array<string, mixed>
     */
    protected function answer(array|Throwable $response): array
    {
        if ($response instanceof Throwable) {
            throw $response;
        }

        if ($this->errorMessage !== null) {
            throw new AiException($this->errorMessage);
        }

        return $response;
    }
}
