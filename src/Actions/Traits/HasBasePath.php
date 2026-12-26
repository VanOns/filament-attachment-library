<?php

namespace VanOns\FilamentAttachmentLibrary\Actions\Traits;

use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Cancel;
use VanOns\FilamentAttachmentLibrary\Support\Path;
use VanOns\LaravelAttachmentLibrary\Models\Attachment;

trait HasBasePath
{
    public ?string $basePath = null;

    public function setBasePath(?string $path): static
    {
        $this->basePath = $path;

        return $this;
    }

    /**
     * The directory a client asked for by its path on the disk. Cancels the action unless that lies
     * below the base path: never the base path itself, never anything outside it.
     */
    protected function directoryBelowBasePath(?string $path): string
    {
        $path = Path::sanitize($path);

        if ($path !== null && Path::isBelow($path, $this->basePath)) {
            return $path;
        }

        Notification::make()
            ->title(__('filament-attachment-library::validation.invalid_path'))
            ->danger()
            ->send();

        throw new Cancel();
    }

    /**
     * The attachment a client asked for by its id, or nothing when it does not exist or lies
     * outside the base path.
     */
    protected function findAttachmentWithinBasePath(mixed $id): ?Attachment
    {
        $attachment = is_scalar($id) ? Attachment::find($id) : null;

        return $attachment && Path::isWithin($attachment->path, $this->basePath) ? $attachment : null;
    }

    /**
     * The same, but cancels the action when there is none. Only for where Filament catches that:
     * while mounting and running the action, not while it builds the schema or the modal.
     */
    protected function attachmentWithinBasePath(mixed $id): Attachment
    {
        if ($attachment = $this->findAttachmentWithinBasePath($id)) {
            return $attachment;
        }

        Notification::make()
            ->title(__('filament-attachment-library::validation.invalid_attachment'))
            ->danger()
            ->send();

        throw new Cancel();
    }
}
