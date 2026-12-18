<?php

namespace VanOns\FilamentAttachmentLibrary\Actions;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use VanOns\FilamentAttachmentLibrary\Actions\Traits\HasBasePath;
use VanOns\FilamentAttachmentLibrary\Livewire\AttachmentBrowser;
use VanOns\LaravelAttachmentLibrary\Facades\AttachmentManager;

class DeleteAttachmentAction extends Action
{
    use HasBasePath;

    protected function setUp(): void
    {
        $this->label(__('filament-attachment-library::views.actions.attachment.delete'));

        // Closes the edit slide-over this may be opened from, whose form would otherwise be stale.
        $this->cancelParentActions();

        $this->requiresConfirmation();

        $this->color('danger');

        // Before the confirmation, so it is never asked for a file that cannot be deleted here.
        $this->mountUsing(fn (array $arguments) => $this->attachmentWithinBasePath($arguments['attachment_id'] ?? null));

        $this->action(function (array $arguments, AttachmentBrowser $livewire) {
            $attachment = $this->attachmentWithinBasePath($arguments['attachment_id'] ?? null);

            $livewire->dispatchToScope('dehighlight-attachment', $attachment->id);

            AttachmentManager::delete($attachment);

            Notification::make()
                ->title(__('filament-attachment-library::notifications.attachment.deleted'))
                ->success()
                ->send();
        });
    }
}
