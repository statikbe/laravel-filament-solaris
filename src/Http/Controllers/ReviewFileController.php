<?php

namespace Statikbe\FilamentSolaris\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Files\HasContent;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Serves a file of a run in review to someone who may review it (spec 69). The
 * `signed` middleware checks the link; this checks the user behind it, so a
 * copied link is useless to anyone else. Everything refused here is a 404.
 *
 * The files come from users and are served from the app's own domain: only types
 * a browser can show without running scripts are sent inline.
 */
class ReviewFileController
{
    /** For a file opened on its own: it may show itself, but not run or load anything. */
    private const CONTENT_SECURITY_POLICY = "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox";

    public function __invoke(Request $request, SolarisBatchRun $run, int $index): Response
    {
        $user = $this->user($request);

        // canReview() lets anyone act on a run without a user, so ask for one first.
        abort_if($user === null || $run->status !== BatchRunStatus::Staged || ! $run->canReview($user), 404);

        $file = AiGenerator::stagedFiles($run)[$index] ?? null;
        abort_if($file === null, 404);

        ['kind' => $kind, 'type' => $type] = ReviewFile::inspect($file);
        $contents = $type !== null && $file instanceof HasContent ? rescue(fn () => $file->content()) : null;
        abort_if($contents === null, 404);

        $inline = $kind !== ReviewFile::DOWNLOAD && ! $request->boolean('download');

        return new Response($contents, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => $this->disposition($inline, $file, $index),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            // The browser's PDF viewer doesn't work in a sandbox.
            ...($kind === ReviewFile::PDF ? [] : ['Content-Security-Policy' => self::CONTENT_SECURITY_POLICY]),
        ]);
    }

    /** The user signed in on the guard the link was made for; null when it no longer exists. */
    private function user(Request $request): ?Authenticatable
    {
        try {
            return auth()->guard((string) $request->query('guard'))->user();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** The header takes no slashes in a name, and only plain ASCII without `%` in the fallback. */
    private function disposition(bool $inline, File $file, int $index): string
    {
        $name = str_replace(['/', '\\'], '-', ReviewFile::nameOf($file, $index));
        $fallback = trim((string) preg_replace('/[^\x20-\x7E]|%/', '-', Str::ascii($name)));

        return HeaderUtils::makeDisposition(
            $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $name,
            $fallback === '' ? 'file' : $fallback,
        );
    }
}
