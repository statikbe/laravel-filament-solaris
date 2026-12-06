@php
    $run = $this->run();
    $open = $this->isOpen();
    $counts = $this->counts();
@endphp

<div class="fi-solaris-review flex flex-col gap-6">
    @if (! $open)
        <x-filament::callout color="gray" :heading="filament_solaris_trans('review.closed', ['status' => $run->status->value])" />
    @else
        <div class="flex flex-wrap items-center gap-2">
            @foreach (['ready' => 'success', 'failed' => 'danger', 'excluded' => 'gray', 'commented' => 'primary'] as $key => $color)
                <x-filament::badge :color="$color">
                    {{ filament_solaris_trans('review.counts.'.$key) }}: {{ $counts[$key] }}
                </x-filament::badge>
            @endforeach
        </div>

        {{ $this->table }}

        <div class="flex flex-col gap-3">
            {{ $this->messageForm }}

            <div class="flex flex-wrap items-center justify-between gap-3">
                <span class="text-sm text-gray-500 dark:text-gray-400">
                    {{ filament_solaris_trans_choice('review.drafts_pending', $counts['drafts'], ['count' => $counts['drafts']]) }}
                </span>

                {{ $this->submitReviewAction }}
            </div>
        </div>

        <div class="flex flex-wrap justify-end gap-3 border-t border-gray-200 pt-4 dark:border-white/10">
            {{ $this->discardAction }}
            {{ $this->approveAction }}
        </div>
    @endif

    <x-filament-actions::modals />
</div>
