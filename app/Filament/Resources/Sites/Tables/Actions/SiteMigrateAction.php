<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sites\Tables\Actions;

use App\Enums\SiteStatus;
use App\Jobs\MigrateSite;
use App\Models\Hosting;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Colors\Color;
use Illuminate\Database\Eloquent\Model;

class SiteMigrateAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'migrate-site';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Migrate Site'));
        $this->modalHeading(fn (): string => __('Migrate Site to Another Server'));
        $this->modalDescription(__('The site files and database will be copied to the selected server. The current site will only be removed after the migration completes successfully.'));
        $this->successNotificationTitle(__('Migration queued'));
        $this->icon('heroicon-o-arrow-right-circle');
        $this->color(Color::Indigo);
        $this->visible(fn (Model $record): bool => $record->status !== SiteStatus::PENDING
            && $record->status !== SiteStatus::MIGRATING);

        $this->schema(fn (Model $record): array => [
            Select::make('target_hosting_id')
                ->label('Target Server')
                ->placeholder('Select the destination server...')
                ->options(fn () => Hosting::query()
                    ->where('id', '!=', $record->hosting_id)
                    ->orderBy('domain')
                    ->get()
                    ->mapWithKeys(fn (Hosting $hosting): array => [$hosting->id => $hosting->name_with_ip]))
                ->searchable()
                ->required()
                ->hint('Only servers different from the current one are listed.'),
        ]);

        $this->action(function (Model $record, array $data): void {
            $targetHosting = Hosting::findOrFail($data['target_hosting_id']);

            MigrateSite::dispatch($record, $targetHosting)->onQueue('high');

            $this->success();
        });
    }
}
