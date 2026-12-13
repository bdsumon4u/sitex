<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Sites\Tables\Actions;

use App\Jobs\MigrateSite;
use App\Models\Hosting;
use App\Models\Site;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Colors\Color;
use Illuminate\Database\Eloquent\Collection;

class BulkSiteMigrateAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'bulk-migrate-site';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Migrate Sites'));
        $this->modalHeading(__('Migrate Selected Sites to Another Server'));
        $this->modalDescription(__('Files and database of each selected site will be copied to the target server. Old sites will only be removed after a fully successful migration.'));
        $this->icon('heroicon-o-arrow-right-circle');
        $this->color(Color::Indigo);

        $this->schema([
            Select::make('target_hosting_id')
                ->label('Target Server')
                ->placeholder('Select the destination server...')
                ->options(fn () => Hosting::query()
                    ->orderBy('domain')
                    ->get()
                    ->mapWithKeys(fn (Hosting $hosting): array => [$hosting->id => $hosting->name_with_ip]))
                ->searchable()
                ->required()
                ->hint('The site(s) will be copied to this server. Current server is unchanged until copy succeeds.'),
        ]);

        $this->action(static function (Collection $records, array $data): void {
            $targetHosting = Hosting::findOrFail($data['target_hosting_id']);

            $queued = 0;

            $records
                ->filter(fn ($record): bool => $record instanceof Site && $record->hosting_id !== $targetHosting->id)
                ->each(static function (Site $site) use ($targetHosting, &$queued): void {
                    MigrateSite::dispatch($site, $targetHosting)->onQueue('high');
                    $queued++;
                });

            Notification::make()
                ->title(__("Migration queued for {$queued} site(s)"))
                ->body(__('You will see the status update to "Migrating" shortly.'))
                ->success()
                ->send();
        });
    }
}
