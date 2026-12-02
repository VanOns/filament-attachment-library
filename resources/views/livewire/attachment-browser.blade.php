@php
    use VanOns\FilamentAttachmentLibrary\Enums\Layout;
@endphp

<div
    class="relative"
    x-data="attachmentDropZone({
        maxBytes: @js(\VanOns\FilamentAttachmentLibrary\Support\TemporaryUploadLimit::bytes()),
        mime: @js($mime),
        extensions: @js($extensions),
        wireDisabled: true,
        nestedUploader: false,
        measureOverlay: true,
        messages: @js([
            'tooLarge' => __('filament-attachment-library::notifications.attachment.upload_failed_too_large', ['max' => \VanOns\FilamentAttachmentLibrary\Support\TemporaryUploadLimit::label()]),
            'wrongType' => __('filament-attachment-library::notifications.attachment.upload_failed_wrong_type'),
            'failed' => __('filament-attachment-library::notifications.attachment.upload_failed'),
        ]),
    })"
    x-on:dragenter.prevent="onDragEnter($event)"
    x-on:scroll.window="updateOverlayHeight()"
    x-on:resize.window="updateOverlayHeight()"
    x-on:dragover.prevent
    x-on:dragleave.prevent="onDragLeave()"
    x-on:drop.prevent="handleDrop($event)"
>
    {{-- Target of the upload buttons: opens the OS file explorer, files go through the drop pipeline --}}
    <input type="file" multiple class="hidden" x-ref="fileInput" x-on:change="onFilesChosen($event)">

    <div x-data="attachmentListing">
        <div class="flex justify-between align-center mb-6 items-center flex-wrap">
            <x-filament-attachment-library::breadcrumbs x-show="! switching" x-transition:enter="transition-opacity duration-300 ease-out" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"/>
            <x-filament-attachment-library::header-actions :$layout :$disableMimeFilter/>
            <x-filament-attachment-library::header-actions-mobile :$layout :$disableMimeFilter/>
        </div>

        <div wire:key="attachment-search-heading">
            @if($search)
                <h1>{{ __('filament-attachment-library::views.browser.search_results') }} <span>{{ $search }}</span></h1>
            @endif
        </div>

        {{-- wire:ignore.self: the height that attachmentListing holds and eases must survive the browser's updates --}}
        <div class="flex flex-col gap-6 mt-4 flex-wrap md:flex-row" x-ref="content" wire:ignore.self>
            {{-- The skeleton and the listing share a grid cell, so they cross-fade in place --}}
            <div
                @class([
                    'grid flex-1 order-2 md:order-1',
                    'opacity-50 pointer-events-none' => $disabled,
                ])
            >
                <x-filament-attachment-library::items.skeleton
                    :layout="$layout"
                    class="col-start-1 row-start-1"
                    x-ref="skeleton"
                    x-show="switching"
                    x-cloak
                    x-transition:leave="transition-opacity duration-300 ease-out" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                />

                <div class="col-start-1 row-start-1 min-w-0" x-ref="list" x-show="! switching" x-transition:enter="transition-opacity duration-300 ease-out" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100">
                    @if(!$directories->isEmpty())
                        <x-filament-attachment-library::items.container :layout="$layout">
                            @foreach($directories as $directory)
                                <div wire:key="directory-browser-item-{{ md5($directory->fullPath) }}">
                                    <x-filament-attachment-library::directory.browser-item
                                        :$directory
                                        :layout="$layout"
                                    />
                                </div>
                            @endforeach
                        </x-filament-attachment-library::items.container>

                        <div class="w-full border-t border-gray-300 dark:border-gray-700 my-6"></div>
                    @endif

                    @if(!$attachments->isEmpty())
                        <div x-data="attachmentSelection({ state: $wire.entangle('selected') })">
                            <x-filament-attachment-library::items.container :layout="$layout">
                                @foreach($attachments as $attachment)
                                    <div wire:key="attachment-browser-item-{{ $attachment->id }}">
                                        <x-filament-attachment-library::attachment.browser-item
                                            :$attachment
                                            :layout="$layout"
                                        />
                                    </div>
                                @endforeach
                            </x-filament-attachment-library::items.container>
                        </div>
                    @endif

                    @if($attachments->isEmpty() && $directories->isEmpty())
                        <x-filament-attachment-library::empty-path-notice :$currentPath/>
                    @endif
                </div>
            </div>

            <x-filament-attachment-library::sidebar :$selected :$currentPath :$scope class="order-1 md:order-2"/>

            <div class="mt-4 w-full order-3" x-bind:class="{ 'invisible': switching }" wire:ignore.self>
                <x-filament::pagination :paginator="$attachments" extreme-links/>
            </div>
        </div>
    </div>

    <x-filament-actions::modals/>

    {{-- Drop overlay: bounded to the component, with a sticky viewport-capped box inside so the
         visible part always fits the window, no matter how long the listing is --}}
    <div
        x-cloak
        x-show="dragDepth > 0 || uploading"
        class="absolute inset-y-0 -inset-x-4 z-10"
    >
        <div x-ref="dropBox" class="sticky top-4 flex max-h-full flex-col items-center justify-center gap-4 rounded-xl border-2 border-dashed border-primary-500 bg-white/85 backdrop-blur-sm dark:bg-gray-900/85">
            <div class="rounded-full bg-primary-100 p-5 dark:bg-primary-500/20">
                <x-filament::icon icon="heroicon-o-arrow-up-tray" class="h-10 w-10 text-primary-600 dark:text-primary-400"/>
            </div>

            <span x-show="! uploading" class="text-lg font-semibold text-gray-900 dark:text-white">
                {{ __('filament-attachment-library::views.browser.drop.prompt') }}
            </span>

            <span x-show="uploading" class="text-lg font-semibold text-gray-900 dark:text-white">
                {{ __('filament-attachment-library::views.browser.drop.uploading') }} <span x-text="progress + '%'"></span>
            </span>
        </div>
    </div>
</div>
