<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Templates\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\CMS\Filament\Utils\HasTable;

final class TemplatesTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $columns): void {
                $columns->unshift(...[
                    TextColumn::make('name')
                        ->searchable(),
                ]);
            },
        );
    }
}
