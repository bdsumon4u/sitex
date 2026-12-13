<?php

namespace App\Filament\Admin\Resources\CloudflareAccounts\Pages;

use App\Filament\Admin\Resources\CloudflareAccounts\CloudflareAccountResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCloudflareAccount extends CreateRecord
{
    protected static string $resource = CloudflareAccountResource::class;
}
