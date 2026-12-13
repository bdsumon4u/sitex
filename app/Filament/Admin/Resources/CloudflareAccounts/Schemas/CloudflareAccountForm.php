<?php

namespace App\Filament\Admin\Resources\CloudflareAccounts\Schemas;

use App\Services\Cloudflare\CloudflareDnsService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;

class CloudflareAccountForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Cloudflare Credentials')
                    ->description('Enter your profile name and API token to automate DNS records.')
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('name')
                            ->label('Account / Profile Name')
                            ->placeholder('e.g. Primary Cloudflare')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('api_token')
                            ->label('Cloudflare API Token')
                            ->password()
                            ->revealable()
                            ->required()
                            ->live(onBlur: true)
                            ->placeholder('Paste Cloudflare API Token here...')
                            ->helperText('Requires "Zone > DNS > Edit" and "Zone > Zone > Edit" permissions.')
                            ->suffixAction(
                                Action::make('testToken')
                                    ->icon('heroicon-m-check-circle')
                                    ->tooltip('Quick Test Token')
                                    ->action(fn (Get $get) => self::runTest($get('api_token')))
                            ),

                        Toggle::make('default_proxied')
                            ->label('Enable Cloudflare Proxy (Orange Cloud)')
                            ->helperText('When enabled, newly created DNS A/CNAME records will be proxied through Cloudflare.')
                            ->default(false),
                    ])
                    ->headerActions([
                        Action::make('testConnection')
                            ->label('Test Connection')
                            ->icon('heroicon-m-bolt')
                            ->color(Color::Emerald)
                            ->action(fn (Get $get) => self::runTest($get('api_token'))),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function runTest(?string $apiToken): void
    {
        if (blank($apiToken)) {
            Notification::make()
                ->title('Please enter an API Token first.')
                ->warning()
                ->send();

            return;
        }

        $result = app(CloudflareDnsService::class)->testToken($apiToken);

        Notification::make()
            ->title($result['success'] ? 'Cloudflare Token Verified' : 'Cloudflare Token Invalid')
            ->body($result['message'])
            ->color($result['success'] ? Color::Emerald : Color::Red)
            ->send();
    }
}
