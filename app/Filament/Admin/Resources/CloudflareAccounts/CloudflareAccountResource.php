<?php

namespace App\Filament\Admin\Resources\CloudflareAccounts;

use App\Filament\Admin\Resources\CloudflareAccounts\Pages\CreateCloudflareAccount;
use App\Filament\Admin\Resources\CloudflareAccounts\Pages\EditCloudflareAccount;
use App\Filament\Admin\Resources\CloudflareAccounts\Pages\ListCloudflareAccounts;
use App\Filament\Admin\Resources\CloudflareAccounts\Schemas\CloudflareAccountForm;
use App\Filament\Admin\Resources\CloudflareAccounts\Tables\CloudflareAccountsTable;
use App\Models\CloudflareAccount;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class CloudflareAccountResource extends Resource
{
    protected static ?string $model = CloudflareAccount::class;

    protected static \UnitEnum|string|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Cloudflare Accounts';

    protected static ?int $navigationSort = 10;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloud;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return CloudflareAccountForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CloudflareAccountsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCloudflareAccounts::route('/'),
            'create' => CreateCloudflareAccount::route('/create'),
            'edit' => EditCloudflareAccount::route('/{record}/edit'),
        ];
    }
}
