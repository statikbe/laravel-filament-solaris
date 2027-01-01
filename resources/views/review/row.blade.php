@php
    use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;

    /** @var \Statikbe\FilamentSolaris\Models\SolarisStagedRecord $record */
    /** @var \Statikbe\FilamentSolaris\Models\SolarisBatchRun $run */
    $source = $record->source ?? [];
    $proposed = $record->proposed ?? [];
    $proposedKeys = array_values(array_unique([...$columns, ...array_keys($proposed)]));
    $metadata = $record->metadata ?? [];
    $badges ??= [];
    $files ??= [];
    // The row modal's schema shows this view one part at a time (spec 63: the Proposed part makes
    // way for the edit inputs in edit mode): summary, source, proposed, draft or history.
    $part ??= 'summary';
    $withHeading ??= true;
@endphp

@if ($part === 'summary')
<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-center gap-2">
        <x-filament::badge :color="match ($record->status->value) { 'ready' => 'success', 'failed' => 'danger', default => 'gray' }">
            {{ filament_solaris_trans('review.status.'.$record->status->value) }}
        </x-filament::badge>
    </div>

    @if (filled($record->reason))
        <x-filament::callout color="danger" :heading="filament_solaris_trans('review.row.reason')" :description="$record->displayReason()" />
    @endif
</div>
@elseif ($part === 'source')
        <section>
            @if ($withHeading)
                <h3 class="mb-2 text-sm font-semibold">{{ filament_solaris_trans('review.row.source') }}</h3>
            @endif

            @if ($source === [] && $files === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ filament_solaris_trans('review.row.no_source') }}</p>
            @endif

            @if ($source !== [])
                <dl class="flex flex-col gap-2 text-sm">
                    @foreach ($source as $key => $value)
                        <div>
                            <dt class="font-medium text-gray-500 dark:text-gray-400">{{ $run->fieldLabel((string) $key) }}</dt>
                            <dd class="whitespace-pre-line break-words">{{ ReviewStagedRun::displayValue($value) ?? '—' }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif

            {{-- What the row was read from (spec 69): in place of a source row, or below its values. --}}
            @if ($files !== [])
                @php($filesHeading = filament_solaris_trans('review.files.heading', ['count' => count($files)]))

                @if ($source !== [])
                    <h4 class="mb-2 mt-4 text-sm font-semibold">{{ $filesHeading }}</h4>
                @endif

                {{-- Scrolls by itself, so a tall file leaves the comment box and the row buttons in view. --}}
                <div class="max-h-[50dvh] overflow-y-auto" tabindex="0" role="region" aria-label="{{ $filesHeading }}">
                    @include('filament-solaris::review.files', ['files' => $files, 'keyPrefix' => 'row'])
                </div>
            @endif
        </section>
@elseif ($part === 'proposed')
        <section>
            @if ($withHeading)
                <h3 class="mb-2 text-sm font-semibold">{{ filament_solaris_trans('review.row.proposed') }}</h3>
            @endif

            @if ($proposed === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ filament_solaris_trans('review.row.no_proposed') }}</p>
            @else
                <dl class="flex flex-col gap-2 text-sm">
                    @foreach ($proposedKeys as $key)
                        <div>
                            <dt class="font-medium text-gray-500 dark:text-gray-400">
                                {{ $run->fieldLabel((string) $key) }}
                                @if ($badges[$key] ?? null)
                                    {{ $badges[$key] }}
                                @endif
                            </dt>
                            <dd class="whitespace-pre-line break-words">{{ ReviewStagedRun::displayValue($proposed[$key] ?? null) ?? '—' }}</dd>
                            @if (is_array($metadata[$key] ?? null) && $metadata[$key] !== [])
                                <dd class="fi-solaris-review-metadata mt-1 flex flex-col gap-0.5 text-xs text-gray-500 dark:text-gray-400">
                                    @foreach ($metadata[$key] as $metaKey => $metaValue)
                                        <span><span class="font-medium">{{ \Illuminate\Support\Str::headline((string) $metaKey) }}:</span> {{ ReviewStagedRun::displayValue($metaValue) ?? '—' }}</span>
                                    @endforeach
                                </dd>
                            @endif
                        </div>
                    @endforeach
                </dl>
            @endif
        </section>
@elseif ($part === 'draft')
    @if ($record->hasDraftComment())
        <section>
            <h3 class="mb-2 text-sm font-semibold">{{ filament_solaris_trans('review.row.draft') }}</h3>
            <p class="whitespace-pre-line text-sm">{{ $record->draft_comment }}</p>
        </section>
    @endif
@elseif ($part === 'history' && ($history = $record->history()) !== [])
    <section>
        <h3 class="mb-2 text-sm font-semibold">{{ filament_solaris_trans('review.row.history') }}</h3>

            <ol class="flex flex-col gap-3 text-sm">
                @foreach ($history as $entry)
                    @if (($entry['kind'] ?? null) === \Statikbe\FilamentSolaris\Support\Batch\StagedRowEditor::HISTORY_KIND)
                        {{-- A hand edit (spec 63): who, when, and per changed field the old and the new value. --}}
                        <li class="fi-solaris-review-edit rounded-lg border border-gray-200 p-3 dark:border-white/10">
                            <div class="mb-1 flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                <x-filament::badge size="sm" color="gray" :icon="\Statikbe\FilamentSolaris\Enums\SolarisIcon::ReviewBadgeEdited->resolve()">
                                    {{ filled($entry['user_name'] ?? null)
                                        ? filament_solaris_trans('review.row.edited_by', ['name' => $entry['user_name']])
                                        : filament_solaris_trans('review.row.edited_by_unknown') }}
                                </x-filament::badge>
                                @if ($entry['fixed'] ?? false)
                                    <x-filament::badge size="sm" color="success">{{ filament_solaris_trans('review.row.fixed_by_hand') }}</x-filament::badge>
                                @endif
                                @if (filled($entry['edited_at'] ?? null))
                                    <span>{{ \Illuminate\Support\Carbon::parse($entry['edited_at'])->isoFormat('lll') }}</span>
                                @endif
                            </div>

                            <dl class="flex flex-col gap-1">
                                @foreach ($entry['changes'] ?? [] as $field => [$old, $new])
                                    <div class="flex flex-wrap gap-1">
                                        <dt class="font-medium">{{ $run->fieldLabel((string) $field) }}:</dt>
                                        <dd class="break-words">
                                            <span class="text-gray-500 line-through dark:text-gray-400">{{ ReviewStagedRun::displayValue($old) ?? filament_solaris_trans('review.row.empty_value') }}</span>
                                            →
                                            <span>{{ ReviewStagedRun::displayValue($new) ?? filament_solaris_trans('review.row.empty_value') }}</span>
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>

                            @if (filled($entry['reason'] ?? null))
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ filament_solaris_trans('review.row.failed_because', ['reason' => $entry['reason']]) }}</p>
                            @endif
                        </li>

                        @continue
                    @endif

                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <div class="mb-1 flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                            @isset($entry['turn'])
                                <span>{{ filament_solaris_trans('review.row.turn', ['turn' => $entry['turn']]) }}</span>
                            @endisset
                            @if (($entry['scope'] ?? null) === \Statikbe\FilamentSolaris\Support\Batch\StagedRowRefinement::SCOPE_ALL)
                                {{-- A message applied to all rows of a tab (spec 64). --}}
                                <x-filament::badge size="sm" color="info" :icon="\Statikbe\FilamentSolaris\Enums\SolarisIcon::ReviewBadgeSentToAll->resolve()">
                                    {{ filament_solaris_trans('review.row.sent_to_all') }}
                                </x-filament::badge>
                            @endif
                            @isset($entry['outcome'])
                                <x-filament::badge size="sm" :color="match ($entry['outcome']) { 'updated' => 'success', 'failed' => 'danger', default => 'gray' }">
                                    {{ filament_solaris_trans('review.outcome.'.$entry['outcome']) }}
                                </x-filament::badge>
                            @endisset
                            @if (filled($entry['sent_at'] ?? null))
                                <span>{{ \Illuminate\Support\Carbon::parse($entry['sent_at'])->isoFormat('lll') }}</span>
                            @endif
                        </div>

                        <p class="whitespace-pre-line">{{ $entry['text'] ?? '' }}</p>

                        @if (($entry['outcome'] ?? null) === 'updated')
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ ($entry['changed'] ?? []) === []
                                    ? filament_solaris_trans('review.row.nothing_changed')
                                    : filament_solaris_trans('review.row.changed_fields', ['fields' => implode(', ', array_map(fn ($f) => $run->fieldLabel((string) $f), $entry['changed']))]) }}
                            </p>
                        @endif

                        @if (filled($entry['reason'] ?? null))
                            <p class="mt-1 text-xs text-danger-600 dark:text-danger-400">{{ $entry['reason'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
    </section>
@endif
