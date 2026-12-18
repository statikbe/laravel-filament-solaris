@php
    use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;

    $run = $this->run();
    $open = $this->isOpen();
    $counts = $this->counts();
    $errorSummary = $this->errorSummary();
@endphp

{{--
    `pending` is set when this component asks its host for refine / approve /
    discard and cleared when the host answers (UPDATED) — or after a timeout,
    so a missing host can never lock the review.
--}}
<div
    class="fi-solaris-review flex flex-col gap-6"
    x-data="{ pending: false, timer: null, runId: @js($runId) }"
    x-on:solaris-review-requested.window="if ($event.detail.runId === runId) { pending = true; clearTimeout(timer); timer = setTimeout(() => pending = false, {{ ReviewStagedRun::PENDING_TIMEOUT_MS }}) }"
    x-on:solaris-review-updated.window="if ($event.detail.runId === runId) { pending = false; clearTimeout(timer) }"
>
    @if (! $open)
        <x-filament::callout
            color="gray"
            :heading="filament_solaris_trans('review.closed', ['status' => filament_solaris_trans('review.run_status.'.$run->status->value)])"
        />
    @else


        @if ($errorSummary !== null)
            <x-filament::callout
                color="danger"
                :icon="\Statikbe\FilamentSolaris\Enums\SolarisIcon::ReviewErrors->resolve()"
                :heading="filament_solaris_trans_choice('review.errors.heading', $errorSummary['count'], ['count' => $errorSummary['count']])"
                :description="$errorSummary['reason']"
            />
        @endif

        <x-filament::tabs class="fi-solaris-review-tabs">
            @foreach ($this->tabs() as $key => $tab)
                <x-filament::tabs.item
                    :active="$activeTab === $key"
                    :icon="$tab['icon']"
                    :badge="$tab['count']"
                    :badge-color="$tab['color']"
                    wire:click="$set('activeTab', '{{ $key }}')"
                >
                    {{ filament_solaris_trans('review.tabs.'.$key) }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        {{ $this->table }}

        <div class="flex flex-col gap-3">
            {{ $this->messageForm }}

            <div class="flex flex-wrap items-center justify-between gap-3">
                <span class="text-sm text-gray-500 dark:text-gray-400">
                    {{ filament_solaris_trans_choice('review.drafts_pending', $counts['drafts'], ['count' => $counts['drafts']]) }}
                </span>

                <div class="flex flex-wrap items-center gap-3" x-bind:inert="pending" x-bind:class="{ 'opacity-50': pending }">
                    {{ $this->applyToAllAction }}
                    {{ $this->submitReviewAction }}
                </div>
            </div>
        </div>

        <div
            class="flex flex-wrap justify-end gap-3 border-t border-gray-200 pt-4 dark:border-white/10"
            x-bind:inert="pending"
            x-bind:class="{ 'opacity-50': pending }"
        >
            <x-filament::loading-indicator x-cloak x-show="pending" class="h-5 w-5 self-center" />
            {{ $this->discardAction }}
            {{ $this->approveAction }}
        </div>
    @endif

    <x-filament-actions::modals />
</div>
