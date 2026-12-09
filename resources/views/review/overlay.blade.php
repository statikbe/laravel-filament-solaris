{{--
    The review overlay of an AiGenerateAction ->withPreview() run (spec 59).
    The review component asks for refine / approve / discard by dispatching
    `solaris-review-requested` on the window; this wrapper sits in the host
    page's DOM (so `$wire` is the page) and relays the request for this run to
    the mounted review action, which rebuilds the generator and answers with
    `solaris-review-updated`.
--}}
<div
    x-data="{ runId: @js($runId) }"
    x-on:solaris-review-requested.window="if ($event.detail.runId === runId) $wire.callMountedAction({ reviewRunId: $event.detail.runId, reviewOperation: $event.detail.operation, reviewMessage: $event.detail.message ?? null, reviewRows: $event.detail.rows ?? null })"
>
    @livewire('filament-solaris.review-staged-run', ['runId' => $runId], key('solaris-review-'.$runId))
</div>
