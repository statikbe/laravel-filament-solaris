{{--
    The files a run was generated from (spec 69), each as its kind allows: an
    image, the browser's PDF viewer, a player, or a name with a link. Shown
    beside the review table and in the row modal; `$keyPrefix` tells them apart.
    Nothing loads before it is in view, and a player not before it is played.

    The links stay the same between requests, and each file has its own key, so
    a re-render leaves a loaded file alone.

    `:spa-mode="false"` on every link: with `->spa()` on the panel, Livewire would
    fetch the file and show it as the next page, scripts included.
--}}
@php
    use Statikbe\FilamentSolaris\Enums\SolarisIcon;
    use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;

    /** @var list<array{index: int, name: string, kind: string, open: ?string, download: ?string}> $files */
@endphp

<ul class="flex flex-col gap-6">
    @foreach ($files as $file)
        <li
            class="fi-solaris-review-file flex min-w-0 flex-col gap-2 text-sm"
            data-kind="{{ $file['kind'] }}"
            wire:key="solaris-review-file-{{ $keyPrefix }}-{{ $file['index'] }}"
        >
            @if ($file['kind'] === ReviewFile::IMAGE)
                {{-- Skipped by the keyboard: "Open full size" below is the same link. --}}
                <a href="{{ $file['open'] }}" target="_blank" rel="noopener" tabindex="-1" class="block">
                    <img
                        src="{{ $file['open'] }}"
                        alt="{{ $file['name'] }}"
                        loading="lazy"
                        decoding="async"
                        class="block h-auto w-full rounded-lg"
                    />
                </a>
            @elseif ($file['kind'] === ReviewFile::PDF)
                <iframe
                    src="{{ $file['open'] }}"
                    title="{{ $file['name'] }}"
                    loading="lazy"
                    {{-- Lower in the row window, whose files scroll within 50dvh: its name and links stay in view. --}}
                    @class([
                        'block w-full rounded-lg border border-gray-200 dark:border-white/10',
                        'h-[40dvh]' => $keyPrefix === 'row',
                        'h-[60dvh]' => $keyPrefix !== 'row',
                    ])
                ></iframe>
            @elseif ($file['kind'] === ReviewFile::AUDIO)
                <audio controls preload="none" src="{{ $file['open'] }}" aria-label="{{ $file['name'] }}" class="block w-full"></audio>
            @endif

            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                @if ($file['kind'] === ReviewFile::LINK)
                    <x-filament::link :href="$file['open']" :spa-mode="false" target="_blank" rel="noopener noreferrer" size="sm" class="min-w-0 wrap-anywhere">
                        {{ $file['name'] }}
                    </x-filament::link>
                @else
                    <span class="min-w-0 wrap-anywhere">{{ $file['name'] }}</span>
                @endif

                @if ($file['kind'] === ReviewFile::MISSING)
                    <span class="text-gray-500 dark:text-gray-400">{{ filament_solaris_trans('review.files.missing') }}</span>
                @endif

                @if ($file['download'] !== null)
                    <div class="flex flex-wrap items-center gap-3">
                        @if (in_array($file['kind'], [ReviewFile::IMAGE, ReviewFile::PDF], true))
                            <x-filament::link :href="$file['open']" :spa-mode="false" target="_blank" rel="noopener" size="sm">
                                {{ filament_solaris_trans('review.files.open') }}
                                <span class="sr-only">{{ $file['name'] }}</span>
                            </x-filament::link>
                        @endif

                        <x-filament::link :href="$file['download']" :spa-mode="false" :download="$file['name']" :icon="SolarisIcon::ReviewFilesDownload->resolve()" size="sm">
                            {{ filament_solaris_trans('review.files.download') }}
                            <span class="sr-only">{{ $file['name'] }}</span>
                        </x-filament::link>
                    </div>
                @endif
            </div>
        </li>
    @endforeach
</ul>
