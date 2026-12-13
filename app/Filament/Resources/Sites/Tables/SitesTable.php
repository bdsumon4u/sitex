<?php

namespace App\Filament\Resources\Sites\Tables;

use App\Enums\SiteStatus;
use App\Filament\Resources\Sites\SiteResource;
use App\Filament\Resources\Sites\Tables\Actions\BulkSiteMaintenanceDownAction;
use App\Filament\Resources\Sites\Tables\Actions\BulkSiteMaintenanceUpAction;
use App\Filament\Resources\Sites\Tables\Actions\ForceUpdateAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteAnonymousLoginAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteDeleteAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteEnvEditorAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteMaintenanceDownAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteMaintenanceUpAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteMigrateAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteRedeployAction;
use App\Filament\Resources\Sites\Tables\Actions\SiteUpdateAction;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Support\Colors\Color;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SitesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('hosting'))
            ->poll('5s')
            ->defaultSort('id', 'desc')
            ->groups([
                Group::make('hosting.domain'),
            ])
            ->columns([
                TextColumn::make('domain')
                    ->url(fn ($record) => 'http://'.$record->domain)
                    ->label('Domain')
                    ->openUrlInNewTab()
                    ->iconPosition('after')
                    ->icon('heroicon-o-link')
                    ->sortable()
                    ->searchable()
                    ->description(fn (Model $record): string => $record->hosting->domain),
                TextColumn::make('status')
                    ->badge()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('laravel_maintenance_mode')
                    ->label(__('State'))
                    ->formatStateUsing(fn (?bool $state): string => $state ? __('Inactive') : __('Live'))
                    ->badge()
                    ->color(fn (?bool $state): string => $state ? 'warning' : 'success')
                    ->sortable(),
                TextColumn::make('renew_date')
                    ->label(__('Renew date'))
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('renew_price')
                    ->label(__('Renew price'))
                    ->numeric(decimalPlaces: 2)
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TrashedFilter::make()
                    ->searchable()
                    ->queries(
                        true: fn ($query) => $query->onlyTrashed(),
                        false: fn ($query) => $query->withoutTrashed(),
                        blank: fn ($query) => $query->withTrashed(),
                    )
                    ->trueLabel('Only Trashed')
                    ->falseLabel('Without Trashed')
                    ->label('With Trashed')
                    ->placeholder('With Trashed'),
                SelectFilter::make('hosting')
                    ->relationship('hosting', 'domain')
                    ->searchable(['domain', 'username'])
                    ->preload(),
                SelectFilter::make('status')
                    ->options(SiteStatus::class)
                    ->searchable(),
                TernaryFilter::make('laravel_maintenance_mode')
                    ->label(__('Laravel maintenance'))
                    ->placeholder(__('All sites'))
                    ->trueLabel(__('In maintenance'))
                    ->falseLabel(__('Live')),
            ])
            ->recordUrl(fn ($record) => SiteResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                ActionGroup::make([
                    SiteAnonymousLoginAction::make(),
                    SiteEnvEditorAction::make(),
                    SiteMaintenanceDownAction::make(),
                    SiteMaintenanceUpAction::make(),
                    SiteRedeployAction::make(),
                    SiteUpdateAction::make(),
                    ForceUpdateAction::make(),
                    SiteMigrateAction::make(),
                    EditAction::make(),
                    SiteDeleteAction::make(),
                ])
                    ->color(Color::Yellow),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkSiteMaintenanceDownAction::make(),
                    BulkSiteMaintenanceUpAction::make(),
                ]),
            ]);
    }
}
