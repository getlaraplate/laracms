<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Comments\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;

final class CommentsTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $columns): void {
                $columns->unshift(...[
                    TextColumn::make('content.title')
                        ->limit(60),
                    TextColumn::make('user.name')
                        ->label(__('cms.fields.author'))
                        ->searchable(),
                    TextColumn::make('body')
                        ->limit(80)
                        ->wrap(),
                ]);
            },
        );
    }
}
