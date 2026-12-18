<?php

namespace VanOns\FilamentAttachmentLibrary\Actions;

use Filament\Actions\Action;
use VanOns\FilamentAttachmentLibrary\Actions\Traits\HasBasePath;

class OpenAttachmentAction extends Action
{
    use HasBasePath;

    protected function setUp(): void
    {
        $this->color('gray');

        $this->url(fn (array $arguments) => $this->findAttachmentWithinBasePath($arguments['attachment_id'] ?? null)?->url);

        $this->openUrlInNewTab();
    }
}
