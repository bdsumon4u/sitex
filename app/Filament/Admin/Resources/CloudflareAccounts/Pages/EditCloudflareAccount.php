<?php

namespace App\Filament\Admin\Resources\CloudflareAccounts\Pages;

use App\Filament\Admin\Resources\CloudflareAccounts\CloudflareAccountResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCloudflareAccount extends EditRecord
{
    protected static string $resource = CloudflareAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
