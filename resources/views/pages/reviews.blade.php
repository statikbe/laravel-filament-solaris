{{-- The Reviews index (spec 60): the runs the signed-in user may review. --}}
<x-filament-panels::page>
    @if ($this->isCapped())
        <x-filament::callout
            color="gray"
            :description="filament_solaris_trans('reviews.capped', ['count' => \Statikbe\FilamentSolaris\Filament\Pages\Reviews::$candidateLimit])"
        />
    @endif

    {{ $this->table }}
</x-filament-panels::page>
