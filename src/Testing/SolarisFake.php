<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Prompts\ImagePrompt;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use LogicException;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris;
use Statikbe\FilamentSolaris\FilamentSolarisServiceProvider;
use Statikbe\FilamentSolaris\Support\HandlerInvocations;
use Throwable;

/**
 * Shared base of the Solaris fakes: activation, reset, call recording and the
 * shared assertions. A fake answers the AI calls started by its
 * {@see callerClass()} (or a subclass of it) through {@see FakeRouter}; a
 * subclass only describes the replies.
 *
 * A reply may return what laravel/ai's fakes accept (an array for structured
 * output, a string, a response object) or throw, so the real error handling runs.
 */
abstract class SolarisFake
{
    /**
     * @var list<array<string, mixed>>
     */
    protected array $calls = [];

    /**
     * @var list<AgentPrompt>
     */
    protected array $prompts = [];

    /**
     * The class whose AI calls this fake answers, e.g. an action class.
     */
    abstract public static function callerClass(): string;

    /**
     * Start answering the caller's AI calls with a new fake.
     */
    public static function activate(): static
    {
        $fake = new static;

        FakeRouter::register(static::callerClass(), $fake);
        $fake->activated();

        return $fake;
    }

    /**
     * Setup a fake needs however it was activated (activate(), fakeEach(),
     * activateError()).
     */
    protected function activated(): void {}

    /**
     * Stop answering the caller's AI calls.
     */
    public static function reset(): void
    {
        if (static::isActive()) {
            FakeRouter::forget(static::callerClass());
        }
    }

    public static function isActive(): bool
    {
        return FakeRouter::registered(static::callerClass()) instanceof static;
    }

    /**
     * The active fake, or a fresh inactive one (so assertions like
     * assertNotCalled() work without activation).
     */
    public static function getInstance(): static
    {
        $fake = FakeRouter::registered(static::callerClass());

        return $fake instanceof static ? $fake : new static;
    }

    /**
     * Answer a text prompt (laravel/ai's fake reply closure arguments).
     */
    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        throw new LogicException(static::class.' does not answer text prompts.');
    }

    /**
     * Answer an image generation: a base64 string or an ImageResponse.
     */
    public function replyToImage(ImagePrompt $prompt): mixed
    {
        throw new LogicException(static::class.' does not answer image generations.');
    }

    /**
     * Answer a transcription: a string or a TranscriptionResponse.
     */
    public function replyToTranscription(TranscriptionPrompt $prompt): mixed
    {
        throw new LogicException(static::class.' does not answer transcriptions.');
    }

    /**
     * A test-setup mistake the fake noticed during a call (e.g. a fakeEach()
     * queue that ran out), which {@see FakeRouter} fails the test with on reset.
     * The call itself failed like a provider error, which the real code may
     * have swallowed into a failed row.
     */
    public function misuse(): ?string
    {
        return null;
    }

    /**
     * @internal Called by {@see FakeRouter} when an action this fake answers
     * hands a payload to the app's handler (see {@see HandlerInvocations}).
     * Ignored unless the fake records handler calls.
     */
    public function recordHandlerCall(mixed $payload): void {}

    /**
     * @internal Called by {@see FakeRouter} for each text prompt this fake answers.
     */
    public function recordPrompt(AgentPrompt $prompt): void
    {
        $this->prompts[] = $prompt;
    }

    /**
     * @return list<AgentPrompt>
     */
    public function prompts(): array
    {
        return $this->prompts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    public function assertCalled(): void
    {
        Assert::assertNotEmpty(
            $this->calls,
            static::failureMessage('Expected '.static::callerLabel().' to be called, but it was not.')
        );
    }

    public function assertNotCalled(): void
    {
        Assert::assertEmpty(
            $this->calls,
            static::failureMessage('Expected '.static::callerLabel().' not to be called, but it was called '.count($this->calls).' times.')
        );
    }

    public function assertCalledTimes(int $count): void
    {
        Assert::assertCount(
            $count,
            $this->calls,
            static::failureMessage('Expected '.static::callerLabel()." to be called {$count} times, but it was called ".count($this->calls).' times.')
        );
    }

    /**
     * Assert that one of this fake's own prompts matches the callback.
     *
     * @param  Closure(AgentPrompt): bool  $callback
     */
    public function assertPrompted(Closure $callback): void
    {
        Assert::assertTrue(
            (new Collection($this->prompts))->contains(fn (AgentPrompt $prompt): bool => $callback($prompt)),
            static::failureMessage('An expected '.static::callerLabel().' prompt was not received.')
        );
    }

    /**
     * @param  array<string, mixed>  $call
     */
    protected function record(array $call): void
    {
        $this->calls[] = $call;
    }

    /**
     * The real code stores files on a disk: fake that disk first unless the
     * test already did, so a faked call never writes to a real disk (or S3). A
     * disk the test faked is left alone, with its files.
     */
    protected function ensureFakedDisk(?string $disk): void
    {
        $disk ??= config('filesystems.default');

        if (is_string($disk) && ! self::isFakedDisk($disk)) {
            Storage::fake($disk);
        }
    }

    /**
     * Whether the disk is one of Laravel's testing disks: Storage::fake() and
     * Storage::persistentFake() both install a local disk rooted under
     * storage/framework/testing/disks (also with a parallel-testing suffix).
     */
    protected static function isFakedDisk(string $disk): bool
    {
        try {
            $filesystem = Storage::disk($disk);
        } catch (Throwable) {
            return false; // e.g. an S3 disk without its SDK: replace it with a fake
        }

        return $filesystem instanceof LocalFilesystemAdapter
            && str_starts_with($filesystem->path(''), storage_path('framework/testing/disks/'));
    }

    /**
     * Point the review files (spec 69) at a fake disk of their own, unless the
     * test faked the configured one: tests then write no real files, and the
     * app's other disks are left alone.
     */
    protected function fakeReviewFilesDisk(): void
    {
        if (self::isFakedDisk(FilamentSolaris::config()->getReviewFilesDisk())) {
            return;
        }

        Storage::fake('solaris-review-testing');

        config([FilamentSolarisServiceProvider::PACKAGE_NAME.'.batch_tracking.review.files.disk' => 'solaris-review-testing']);
    }

    /**
     * The assertion message, plus a hint when the app replaced one of the
     * router's laravel/ai fakes (so calls may have bypassed this fake).
     */
    protected static function failureMessage(string $message): string
    {
        $hint = FakeRouter::replacedFakesHint();

        return $hint === null ? $message : $message.' '.$hint;
    }

    protected static function callerLabel(): string
    {
        return class_basename(static::callerClass());
    }
}
