@php
    use VanOns\FilamentAttachmentLibrary\Enums\Layout;
@endphp

@props(['layout'])

{{-- Same sizes as the grid and list items, while the browser opens another directory --}}
<div {{ $attributes }} aria-hidden="true">
    <x-filament-attachment-library::items.container :layout="$layout">
        @for($i = 0; $i < 6; $i++)
            @if($layout === Layout::GRID)
                <div class="overflow-hidden rounded-xl border shadow-xs border-black/10 dark:border-white/10">
                    <div class="aspect-square w-full fal-skeleton"></div>

                    <div class="p-2 bg-white dark:bg-gray-900 border-t border-black/10 dark:border-white/10">
                        <div class="flex h-5 items-center"><div class="h-3.5 w-2/3 rounded fal-skeleton"></div></div>
                        <div class="flex h-5 items-center"><div class="h-3.5 w-1/3 rounded fal-skeleton"></div></div>
                    </div>
                </div>
            @else
                <div class="flex flex-row items-center gap-x-3 h-16 w-full p-2 rounded-xl shadow border border-black/10 dark:border-white/10 bg-white dark:bg-gray-900">
                    <div class="size-12 shrink-0 rounded-lg fal-skeleton"></div>

                    <div class="flex-1">
                        <div class="flex h-5 items-center"><div class="h-3.5 w-1/2 rounded fal-skeleton"></div></div>
                        <div class="flex h-5 items-center"><div class="h-3.5 w-1/4 rounded fal-skeleton"></div></div>
                    </div>
                </div>
            @endif
        @endfor
    </x-filament-attachment-library::items.container>
</div>
