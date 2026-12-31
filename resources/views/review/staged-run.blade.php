@php
    use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;

    $run = $this->run();
    $open = $this->isOpen();
    $counts = $this->counts();
    $errorSummary = $this->errorSummary();
    $files = $this->fileLinks();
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

        @if ($files === [])
            {{ $this->table }}
        @else
            {{--
                The files (spec 69) sit beside the table when this component is wide enough for
                both (`@5xl`, 1024px), above it otherwise; closed, they leave it the full width.
                They start open only when beside it. The observer measures once there is a width
                to measure: in an overlay this renders before the modal is shown.
                Not `@container` on the whole component: that would trap its fixed modals.
            --}}
            <div
                class="@container"
                x-data="{ filesOpen: false }"
                x-init="new ResizeObserver(([entry], observer) => {
                    if (entry.contentRect.width > 0) {
                        observer.disconnect()
                        filesOpen = entry.contentRect.width >= 1024
                    }
                }).observe($el)"
                wire:key="solaris-review-layout-{{ $runId }}"
            >
                <div
                    class="grid grid-cols-1 items-start gap-6"
                    x-bind:class="{ '@5xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]': filesOpen }"
                >
                    <section
                        class="fi-solaris-review-files flex min-w-0 flex-col gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
                        x-bind:class="{ '@5xl:sticky @5xl:top-20 @5xl:order-last @5xl:max-h-[calc(100dvh-10rem)] @5xl:overflow-y-auto': filesOpen }"
                        aria-labelledby="solaris-review-files-heading-{{ $runId }}"
                        wire:key="solaris-review-files-{{ $runId }}"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h3 id="solaris-review-files-heading-{{ $runId }}" class="text-sm font-semibold text-gray-950 dark:text-white">
                                {{ filament_solaris_trans('review.files.heading', ['count' => count($files)]) }}
                            </h3>

                            <x-filament::button
                                color="gray"
                                size="sm"
                                :icon="\Statikbe\FilamentSolaris\Enums\SolarisIcon::ReviewFilesToggle->resolve()"
                                aria-controls="solaris-review-files-{{ $runId }}"
                                x-bind:aria-expanded="filesOpen"
                                x-on:click="filesOpen = ! filesOpen"
                            >
                                <span x-show="! filesOpen">{{ filament_solaris_trans('review.files.show') }}</span>
                                <span x-cloak x-show="filesOpen">{{ filament_solaris_trans('review.files.hide') }}</span>
                            </x-filament::button>
                        </div>

                        <div id="solaris-review-files-{{ $runId }}" x-cloak x-show="filesOpen">
                            @include('filament-solaris::review.files', ['files' => $files, 'keyPrefix' => 'panel'])
                        </div>
                    </section>

                    <div class="min-w-0">
                        {{ $this->table }}
                    </div>
                </div>
            </div>
        @endif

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
