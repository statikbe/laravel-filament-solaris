@props(['labels', 'rows', 'kept' => 0, 'gone' => [], 'deletesRecords' => false])

{{-- The items the AI adds to a repeater (spec 66). Every value is text here, whatever its own preview is. --}}
@if ($rows === [])
    <p>{{ filament_solaris_trans('preview.items.none') }}</p>
@else
    <div class="overflow-x-auto">
        <table>
            <thead>
                <tr>
                    @foreach ($labels as $label)
                        <th>{{ $label }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        @foreach ($row as $cell)
                            <td>
                                @if (is_array($cell))
                                    @if ($cell['rows'] !== [])
                                        @include('filament-solaris::components.preview-items', [...$cell, 'kept' => 0, 'gone' => []])
                                    @endif
                                @else
                                    {{ $cell }}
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
    <p>{{ filament_solaris_trans_choice('preview.items.kept', $kept, ['count' => $kept]) }}</p>
@endif

@if ($gone !== [])
    <p>
        <strong>{{ filament_solaris_trans_choice($deletesRecords ? 'preview.items.deleted' : 'preview.items.removed', count($gone), ['count' => count($gone)]) }}</strong>
    </p>
    <ul>
        @foreach ($gone as $summary)
            <li>{{ $summary === '' ? '—' : $summary }}</li>
        @endforeach
    </ul>
@endif
