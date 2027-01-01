@props(['labels', 'rows', 'changes' => [], 'kept' => 0, 'updates' => false, 'gone' => [], 'deletesRecords' => false])

{{--
    The items the AI adds to a repeater (spec 66) and those it changes (spec 74). Every value is text here, whatever its own preview is.
    `not-prose` and its own classes: not every app has the typography plugin the preview's HTML relies on.
--}}
<div class="not-prose flex flex-col gap-4 text-sm text-gray-900 dark:text-gray-100">
    @foreach ($changes as $change)
        <div class="flex flex-col gap-1">
            <p class="font-medium">{{ $change['title'] }}</p>
            <dl class="flex flex-col gap-1 border-s-2 border-gray-200 ps-3 dark:border-white/10">
                @foreach ($change['fields'] as $field)
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ $field['label'] }}</dt>
                        <dd>
                            @isset($field['items'])
                                @include('filament-solaris::components.preview-items', [...$field['items'], 'kept' => 0, 'updates' => false, 'gone' => []])
                            @else
                                @if ($field['from'] !== '')
                                    <del class="whitespace-pre-line break-words text-gray-500 dark:text-gray-400">{{ $field['from'] }}</del>
                                @endif
                                <ins class="whitespace-pre-line break-words no-underline">{{ $field['to'] === '' ? '—' : $field['to'] }}</ins>
                            @endisset
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>
    @endforeach

    @if ($rows !== [] && $changes !== [])
        <p class="font-medium">{{ filament_solaris_trans('preview.items.new') }}</p>
    @endif

    @if ($rows === [] && $changes === [])
        <p class="text-gray-500 dark:text-gray-400">{{ filament_solaris_trans('preview.items.none') }}</p>
    @elseif ($rows !== [])
        <div class="overflow-x-auto">
            <table class="w-full divide-y divide-gray-200 dark:divide-white/10">
                <thead>
                    <tr>
                        @foreach ($labels as $label)
                            <th class="px-3 py-2 text-start font-medium text-gray-500 first:ps-0 last:pe-0 dark:text-gray-400">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($rows as $row)
                        <tr>
                            @foreach ($row as $cell)
                                <td class="px-3 py-2 align-top first:ps-0 last:pe-0">
                                    @if (! is_array($cell))
                                        <span class="whitespace-pre-line break-words">{{ $cell }}</span>
                                    @elseif (count($cell['labels']) === 1 && ! is_array($cell['rows'][0][0] ?? null))
                                        {{-- One field per item: a list says it without a header. --}}
                                        <ul class="list-disc ps-4">
                                            @foreach ($cell['rows'] as $innerRow)
                                                <li>{{ $innerRow[0] }}</li>
                                            @endforeach
                                        </ul>
                                    @elseif ($cell['rows'] !== [])
                                        @include('filament-solaris::components.preview-items', [...$cell, 'changes' => [], 'kept' => 0, 'updates' => false, 'gone' => []])
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($kept > 0)
        <p class="text-gray-500 dark:text-gray-400">{{ filament_solaris_trans_choice($updates ? 'preview.items.unchanged' : 'preview.items.kept', $kept, ['count' => $kept]) }}</p>
    @endif

    @if ($gone !== [])
        <x-filament::callout
            :color="$deletesRecords ? 'danger' : 'warning'"
            :heading="filament_solaris_trans_choice($deletesRecords ? 'preview.items.deleted' : 'preview.items.removed', count($gone), ['count' => count($gone)])"
        >
            <x-slot name="description">
                <ul class="list-disc ps-4">
                    @foreach ($gone as $summary)
                        <li>{{ $summary === '' ? '—' : $summary }}</li>
                    @endforeach
                </ul>
            </x-slot>
        </x-filament::callout>
    @endif
</div>
