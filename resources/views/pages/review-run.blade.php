{{--
    The review page of one staged run (spec 60). While the run is preparing or
    being written the page polls; once Staged it embeds the review component,
    which asks this page (its host) for refine / approve / discard.
--}}
@php
    $run = $this->run();
    $state = $this->state();
@endphp

<x-filament-panels::page>
    <div class="fi-solaris-review-page flex flex-col gap-6" @if ($this->polls()) wire:poll.5s @endif data-state="{{ $state }}">
        @switch ($state)
            @case ('review')
                @livewire('filament-solaris.review-staged-run', ['runId' => $run->id], key('solaris-review-page-'.$run->id))
                @break

            @case ('preparing')
                <x-filament::callout
                    color="info"
                    :heading="filament_solaris_trans('reviews.page.preparing_heading')"
                    :description="filament_solaris_trans('reviews.page.preparing_description')"
                />
                @break

            @case ('writing')
                <x-filament::callout
                    color="info"
                    :heading="filament_solaris_trans('reviews.page.writing_heading')"
                    :description="filament_solaris_trans('reviews.page.writing_description', ['total' => $run->total ?? 0, 'done' => $run->succeeded + $run->failed])"
                />
                @break

            @case ('not_here')
                <x-filament::callout
                    color="warning"
                    :heading="filament_solaris_trans('reviews.page.not_here_heading')"
                    :description="filament_solaris_trans('reviews.page.not_here_description', ['action' => \Illuminate\Support\Str::headline($run->action_name)])"
                />
                @break

            @case ('failed')
                <x-filament::callout
                    color="danger"
                    :heading="filament_solaris_trans('reviews.page.failed_heading')"
                    :description="filament_solaris_trans('reviews.page.failed_description', ['failed' => $run->failed])"
                />
                @break

            @case ('completed')
                <x-filament::callout
                    color="success"
                    :heading="filament_solaris_trans('reviews.page.completed_heading')"
                    :description="filament_solaris_trans('reviews.page.completed_description', ['succeeded' => $run->succeeded, 'failed' => $run->failed])"
                />
                @break

            @default
                <x-filament::callout
                    color="gray"
                    :heading="filament_solaris_trans('review.closed', ['status' => filament_solaris_trans('review.run_status.'.$run->status->value)])"
                />
        @endswitch

        @if (in_array($state, ['failed', 'completed'], true))
            @php($problems = $this->problems())

            @if ($problems->isNotEmpty())
                <section class="flex flex-col gap-3">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                        {{ filament_solaris_trans('reviews.page.problems_heading') }}
                    </h2>

                    <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
                        @foreach ($problems as $problem)
                            <li class="flex flex-wrap gap-3 py-2" wire:key="solaris-problem-{{ $problem->id }}">
                                <span class="font-mono text-gray-500 dark:text-gray-400">{{ $problem->identifier ?? '—' }}</span>
                                <span class="text-gray-950 dark:text-white">{{ $problem->displayReason() }}</span>
                            </li>
                        @endforeach
                    </ul>

                    @php($moreProblems = $run->problems()->count() - $problems->count())
                    @if ($moreProblems > 0)
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ filament_solaris_trans('reviews.page.problems_more', ['count' => $moreProblems]) }}
                        </p>
                    @endif
                </section>
            @endif

            @php($reportUrls = $this->reportUrls())
            @if ($reportUrls !== [])
                <div class="flex flex-wrap gap-3">
                    @foreach ($reportUrls as $format => $url)
                        <x-filament::button tag="a" :href="$url" color="gray" icon="heroicon-o-arrow-down-tray">
                            {{ filament_solaris_trans('reviews.page.download_'.$format) }}
                        </x-filament::button>
                    @endforeach
                </div>
            @endif
        @endif

        @if ($state !== 'review')
            <div>
                <x-filament::link :href="$this->indexUrl()" icon="heroicon-o-arrow-left">
                    {{ filament_solaris_trans('reviews.page.back') }}
                </x-filament::link>
            </div>
        @endif
    </div>
</x-filament-panels::page>
