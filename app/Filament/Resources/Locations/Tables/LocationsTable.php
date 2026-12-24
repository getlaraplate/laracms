<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Locations\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\CMS\Models\Location;
use Laraplate\Core\Filament\Utils\HasTable;

final class LocationsTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $columns): void {
                $columns->unshift(...[
                    TextColumn::make('name')
                        ->searchable()
                        ->limit(),
                    TextColumn::make('slug')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: true),
                    TextColumn::make('address')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: false),
                    TextColumn::make('city')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: false),
                    TextColumn::make('province')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: false),
                    TextColumn::make('country')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: false),
                    TextColumn::make('postcode')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: false),
                    TextColumn::make('zone')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: false),
                    TextColumn::make('geolocation')
                        ->toggleable(isToggledHiddenByDefault: true),
                    TextColumn::make('map')
                        ->formatStateUsing(static fn (Location $record): string => sprintf('<div class="space-y-1">%s->getLatitude() %s->getLongitude()</div>', $record->geolocation, $record->geolocation))
                        ->html()
                        ->toggleable(isToggledHiddenByDefault: true),
                ]);
            },
        );
    }
}
