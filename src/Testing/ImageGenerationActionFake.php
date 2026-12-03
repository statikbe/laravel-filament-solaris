<?php

namespace Statikbe\FilamentSolaris\Testing;

use Closure;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Files\File;
use Laravel\Ai\Prompts\ImagePrompt;
use PHPUnit\Framework\Assert;
use Statikbe\FilamentSolaris\Actions\ImageGenerationAction;
use Statikbe\FilamentSolaris\Support\AiCallContext;
use Throwable;

/**
 * Fake for {@see ImageGenerationAction} (and subclasses). The action's image
 * generations, including the preview's refinement turns, are answered through
 * laravel/ai's image fake with a small PNG, so the real storage (the action's
 * disk, directory and visibility), preview, events and error notifications run.
 * The action's disk is faked first when the test didn't (see ensureFakedDisk()).
 */
class ImageGenerationActionFake extends SolarisFake
{
    /**
     * A 1×1 transparent PNG, base64-encoded.
     */
    public const IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /**
     * @var list<ImagePrompt>
     */
    protected array $imagePrompts = [];

    /**
     * @var array<int, array{name: string, message: string, attachments: array<int, mixed>}>
     */
    protected array $refinementCalls = [];

    public static function callerClass(): string
    {
        return ImageGenerationAction::class;
    }

    /**
     * Answer the action's image generation with {@see IMAGE}. A refinement turn
     * (see the call's descriptor) is recorded as a refinement, any other
     * generation as a call.
     */
    public function replyToImage(ImagePrompt $prompt): mixed
    {
        $this->imagePrompts[] = $prompt;

        $call = AiCallContext::descriptor();
        $name = $call->name ?? static::callerLabel();
        $attachments = $prompt->attachments->values()->all();

        if ($call?->refinement) {
            $this->recordRefinementCall($name, $call->prompt ?? $prompt->prompt, $attachments);
        } else {
            $this->recordCall(
                $name,
                $prompt->prompt,
                $prompt->size,
                $prompt->quality,
                $call?->provider,
                $call?->model,
                $prompt->timeout,
                $call?->disk,
                $call->directory ?? 'ai-images',
                $attachments,
            );
        }

        $this->ensureFakedDisk($call?->disk);

        return self::IMAGE;
    }

    /**
     * The real code stores the reply on the action's disk: fake that disk
     * first unless the test already did, so a faked image never reaches a real
     * disk (or S3). A disk the test faked is left alone, with its files.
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
     * The image generations this fake answered.
     *
     * @return list<ImagePrompt>
     */
    public function imagePrompts(): array
    {
        return $this->imagePrompts;
    }

    /**
     * Record a call to the image generation action.
     *
     * @param  Lab|array<string, string>|array<int, string>|string|null  $provider
     * @param  array<File>  $attachments
     */
    public function recordCall(
        string $actionName,
        string $prompt,
        ?string $size = null,
        ?string $quality = null,
        Lab|array|string|null $provider = null,
        ?string $model = null,
        ?int $timeout = null,
        ?string $disk = null,
        string $directory = 'ai-images',
        array $attachments = [],
    ): void {
        $this->record([
            'name' => $actionName,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality,
            'provider' => $provider,
            'model' => $model,
            'timeout' => $timeout,
            'disk' => $disk,
            'directory' => $directory,
            'attachments' => $attachments,
        ]);
    }

    /**
     * Assert with a callback on the last call's data.
     *
     * Callback signature: (prompt, size, quality, provider, model, timeout, disk, directory, attachments).
     * Existing tests using fewer parameters continue to work since PHP closures
     * silently accept extra positional arguments.
     */
    public function assertCalledWith(Closure $callback): void
    {
        $this->assertCalled();

        $lastCall = $this->calls[array_key_last($this->calls)];

        $callback(
            $lastCall['prompt'],
            $lastCall['size'] ?? null,
            $lastCall['quality'] ?? null,
            $lastCall['provider'] ?? null,
            $lastCall['model'] ?? null,
            $lastCall['timeout'] ?? null,
            $lastCall['disk'] ?? null,
            $lastCall['directory'] ?? 'ai-images',
            $lastCall['attachments'] ?? [],
        );
    }

    /**
     * Assert that one of the image generations this fake answered (calls and
     * refinement turns) matches the callback.
     *
     * @param  Closure(ImagePrompt): bool  $callback
     */
    public function assertGenerated(Closure $callback): void
    {
        Assert::assertTrue(
            (new Collection($this->imagePrompts))->contains(fn (ImagePrompt $prompt): bool => $callback($prompt)),
            static::failureMessage('An expected '.static::callerLabel().' image generation was not made.')
        );
    }

    // ──────────────────────────────────────────────────────────────
    //  Refinement
    // ──────────────────────────────────────────────────────────────

    /**
     * Record a refinement call.
     *
     * @param  array<int, mixed>  $attachments
     */
    public function recordRefinementCall(string $actionName, string $message, array $attachments = []): void
    {
        $this->refinementCalls[] = [
            'name' => $actionName,
            'message' => $message,
            'attachments' => $attachments,
        ];
    }

    /**
     * Assert that at least one refinement was made.
     */
    public function assertRefined(): void
    {
        Assert::assertNotEmpty(
            $this->refinementCalls,
            static::failureMessage('Expected a refinement call, but none was made.')
        );
    }

    /**
     * Assert with a callback on the last refinement call.
     */
    public function assertRefinedWith(Closure $callback): void
    {
        $this->assertRefined();

        $lastCall = $this->refinementCalls[array_key_last($this->refinementCalls)];
        $callback($lastCall['message'], $lastCall['attachments']);
    }

    /**
     * Assert the number of refinement calls.
     */
    public function assertRefinedTimes(int $count): void
    {
        Assert::assertCount(
            $count,
            $this->refinementCalls,
            static::failureMessage("Expected {$count} refinement calls, but got ".count($this->refinementCalls).'.')
        );
    }
}
