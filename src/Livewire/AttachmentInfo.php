<?php

namespace VanOns\FilamentAttachmentLibrary\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use VanOns\FilamentAttachmentLibrary\Concerns\DispatchesToScope;
use VanOns\FilamentAttachmentLibrary\Support\Path;
use VanOns\FilamentAttachmentLibrary\ViewModels\AttachmentViewModel;
use VanOns\LaravelAttachmentLibrary\Models\Attachment;

class AttachmentInfo extends Component
{
    use DispatchesToScope;

    public ?AttachmentViewModel $attachment = null;

    public string $class = '';

    public ?string $currentPath = null;

    #[Locked]
    public ?string $basePath = null;

    public bool $contained = true;

    public array $selected = [];

    #[On('highlight-attachment.{scope}')]
    public function highlightAttachment(?int $id): void
    {
        // Clears the instant loading overlay shown by the browser the moment a selection is made.
        $this->dispatch('attachment-info-ready', scope: $this->scope);

        $attachment = Attachment::find($id);

        // Any client can send this event, so an id says nothing about where the attachment lies.
        if (!$attachment || !Path::isWithin($attachment->path, $this->basePath)) {
            $this->attachment = null;
            return;
        }

        $this->attachment = new AttachmentViewModel($attachment);
    }

    #[On('dehighlight-attachment.{scope}')]
    public function dehighlightAttachment(int $id): void
    {
        if (isset($this->attachment) && $this->attachment->id !== $id) {
            return;
        }

        $this->attachment = null;
    }

    public function placeholder()
    {
        return <<<'HTML'
        <div class="p-6 flex-1 sticky top-24 w-full min-w-[400px] flex-grow-0 self-start rounded-l-xl bg-white dark:bg-gray-900 rounded-lg hidden md:block max-w-md">
            <x-filament::loading-indicator class="h-8 w-8 mx-auto"/>
        </div>
        HTML;
    }

    public function render(): View
    {
        return view('filament-attachment-library::livewire.attachment-info');
    }
}
