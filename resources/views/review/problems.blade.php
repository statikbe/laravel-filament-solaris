{{-- The problems of a closed review run (ReviewRunProblems): kind tabs when there is more than one kind, then the table. --}}
<div class="fi-solaris-review-problems flex flex-col gap-4">
    @php($tabs = $this->tabs())

    @if ($tabs !== [])
        <x-filament::tabs class="fi-solaris-review-problems-tabs">
            @foreach ($tabs as $key => $tab)
                <x-filament::tabs.item
                    :active="$activeTab === $key"
                    :icon="$tab['icon']"
                    :badge="$tab['count']"
                    :badge-color="$tab['color']"
                    wire:click="$set('activeTab', '{{ $key }}')"
                >
                    {{ $key === 'all' ? filament_solaris_trans('reviews.problems.tabs.all') : filament_solaris_trans('reviews.problems.types.'.$key) }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
    @endif

    {{ $this->table }}

    <x-filament-actions::modals />
</div>
