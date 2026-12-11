<?php

namespace App\Filament\Resources\Tags\Pages;

use App\Filament\Resources\Tags\TagResource;
use Filament\Resources\Pages\EditRecord;

class EditTag extends EditRecord
{
    protected static string $resource = TagResource::class;

    protected function getHeaderActions(): array
    {
        return [
            TagResource::deleteAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return TagResource::getUrl('index');
    }
}
