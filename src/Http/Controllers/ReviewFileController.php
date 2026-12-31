<?php

namespace Statikbe\FilamentSolaris\Http\Controllers;

use Filament\Facades\Filament;
use Filament\Models\Contracts\HasTenants;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Files\HasContent;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Exceptions\StagedRunException;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;
use Statikbe\FilamentSolaris\Support\Batch\StagedRunTenant;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Serves a file of a run in review to the user the link was made for (spec 69).
 * The `signed` middleware checks the link; this checks that user, with the same
 * policy as the review itself. Everything refused here is a 404.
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
        // Livewire's navigate ignores the headers below and shows whatever it fetches as the next page, scripts included.
        abort_if($request->hasHeader('X-Livewire-Navigate'), 404);

        abort_unless($run->status === BatchRunStatus::Staged && $this->mayReview($request, $run), 404);

        $file = AiGenerator::stagedFiles($run)[$index] ?? null;
        abort_if($file === null, 404);

        ['kind' => $kind, 'type' => $type] = ReviewFile::inspect($file);
        $contents = $type !== null && $file instanceof HasContent ? rescue(fn () => $file->content()) : null;
        abort_if($contents === null, 404);

        $inline = $kind !== ReviewFile::DOWNLOAD && ! $request->boolean('download');

        $headers = [
            'Content-Type' => $type,
            'Content-Disposition' => $this->disposition($inline, $file, $index),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            // The browser's PDF viewer doesn't work in a sandbox.
            ...($kind === ReviewFile::PDF ? [] : ['Content-Security-Policy' => self::CONTENT_SECURITY_POLICY]),
        ];

        return $kind === ReviewFile::AUDIO
            ? $this->audio($request, $contents, $headers)
            : new Response($contents, 200, $headers);
    }

    /**
     * Whether the link was made for the user signed in on its guard, and the
     * review would let them in ({@see SolarisBatchRun::ensureReviewer()}). This
     * route belongs to no panel, so it first sets what a panel sets for that
     * check: the default guard and, for a run staged in one, the tenant.
     */
    private function mayReview(Request $request, SolarisBatchRun $run): bool
    {
        $guard = (string) $request->query('guard');

        try {
            $user = auth()->guard($guard)->user();

            if ($user === null || (string) $user->getAuthIdentifier() !== $request->query('viewer')) {
                return false;
            }

            auth()->shouldUse($guard);

            if (! $this->enterTenant($run, $user)) {
                return false;
            }

            $run->ensureReviewer($user);

            return true;
        } catch (StagedRunException|InvalidArgumentException) {
            // Not a reviewer; or a guard, tenant or configurator that is gone or was tampered with.
            return false;
        }
    }

    /**
     * Make the run's own tenant the current one. False when it no longer exists
     * or the user may not access it. A run without a tenant needs none.
     *
     * @throws InvalidArgumentException when the tenant cannot be trusted
     */
    private function enterTenant(SolarisBatchRun $run, Authenticatable $user): bool
    {
        $stagedIn = AiGenerator::stagedReviewTenant($run);

        if ($stagedIn === null) {
            return true;
        }

        $tenant = StagedRunTenant::resolve($stagedIn);

        if ($tenant === null || ($user instanceof HasTenants && ! $user->canAccessTenant($tenant))) {
            return false;
        }

        Filament::setTenant($tenant, isQuiet: true);

        return true;
    }

    /**
     * Audio, in parts when the player asks for one: Safari plays nothing without.
     * Answers a single byte range; any other `Range` header is ignored, as is one
     * with `If-Range`, since we send no version to compare it with.
     *
     * @param  array<string, string>  $headers
     */
    private function audio(Request $request, string $contents, array $headers): Response
    {
        $size = strlen($contents);
        $status = 200;

        if (! $request->headers->has('If-Range')
            && preg_match('/^bytes=(?:(\d+)-(\d*)|-(\d+))$/iD', (string) $request->header('Range'), $range, PREG_UNMATCHED_AS_NULL) === 1) {
            [, $from, $to, $last] = $range;

            // `-n` asks for the last n bytes. Too large a number becomes PHP_INT_MAX.
            $start = $from === null ? max(0, $size - (int) $last) : (int) $from;
            $end = in_array($to, [null, ''], true) ? PHP_INT_MAX : (int) $to;

            if ($start <= $end && $start < $size) {
                $end = min($end, $size - 1);
                $status = 206;
                $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
                $contents = substr($contents, $start, $end - $start + 1);
            } elseif ($start <= $end) {
                $status = 416;
                $headers['Content-Range'] = "bytes */{$size}";
                $contents = '';
            }
        }

        return new Response($contents, $status, [
            ...$headers,
            'Accept-Ranges' => 'bytes',
            'Content-Length' => (string) strlen($contents),
        ]);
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
