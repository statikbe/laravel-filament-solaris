@php
    use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;

    /** @var \Statikbe\FilamentSolaris\Models\SolarisBatchProblem $problem */
    /** @var \Statikbe\FilamentSolaris\Models\SolarisBatchRun $run */
    $input = $problem->input ?? [];
@endphp

<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-center gap-2">
        <x-filament::badge :color="\Statikbe\FilamentSolaris\Livewire\ReviewRunProblems::KINDS[$problem->type]['color'] ?? 'gray'">
            {{ $kind }}
        </x-filament::badge>
    </div>

    <x-filament::callout color="danger" :heading="filament_solaris_trans('reviews.problems.columns.reason')">
        <x-slot name="description">
            <span class="whitespace-pre-line break-words">{{ $problem->displayReason() }}</span>
        </x-slot>
    </x-filament::callout>

    <section>
        <h3 class="mb-2 text-sm font-semibold">{{ filament_solaris_trans('reviews.problems.columns.input') }}</h3>

        @if ($input === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ filament_solaris_trans('reviews.problems.no_input') }}</p>
        @else
            <dl class="flex flex-col gap-2 text-sm">
                @foreach ($input as $key => $value)
                    <div>
                        <dt class="font-medium text-gray-500 dark:text-gray-400">{{ $run->fieldLabel((string) $key) }}</dt>
                        <dd class="whitespace-pre-line break-words">{{ ReviewStagedRun::displayValue($value) ?? '—' }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </section>
</div>
