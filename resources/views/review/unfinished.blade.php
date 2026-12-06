{{--
    The unfinished reviews step of an AiGenerateAction ->withPreview() action
    (spec 59): the signed-in user's Staged runs of this action on this page,
    newest first, each with Resume and Discard. "Start a new run anyway" is the
    modal's submit button.
--}}
<div class="fi-solaris-unfinished-reviews flex flex-col gap-3">
    @if ($runs->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ filament_solaris_trans('review.unfinished.none') }}
        </p>
    @else
        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($runs as $run)
                @php($runCounts = $counts[$run->id])

                <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="solaris-unfinished-{{ $run->id }}" data-run-id="{{ $run->id }}">
                    <div class="flex flex-col gap-0.5">
                        <span class="text-sm font-medium text-gray-950 dark:text-white" title="{{ $run->created_at?->toDateTimeString() }}">
                            {{ filament_solaris_trans('review.unfinished.started', ['time' => $run->created_at?->diffForHumans() ?? '—']) }}
                        </span>
                        <span class="text-sm text-gray-500 dark:text-gray-400">
                            {{ filament_solaris_trans('review.unfinished.summary', ['total' => $run->total ?? ($runCounts['ready'] + $runCounts['failed'] + $runCounts['excluded']), 'ready' => $runCounts['ready'], 'failed' => $runCounts['failed']]) }}
                        </span>
                    </div>

                    <div class="flex items-center gap-2">
                        {{ $discardAction(['runId' => $run->id]) }}
                        {{ $resumeAction(['runId' => $run->id]) }}
                    </div>
                </li>
            @endforeach
        </ul>

        @if ($more > 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ filament_solaris_trans('review.unfinished.more', ['count' => $more]) }}
            </p>
        @endif
    @endif
</div>
