<?php

namespace App\Filament\Admin\Resources\CloudflareAccounts\Pages;

use App\Filament\Admin\Resources\CloudflareAccounts\CloudflareAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCloudflareAccounts extends ListRecords
{
    protected static string $resource = CloudflareAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
