<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Comments\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;

final class CommentForm
{
    use HasForm;

    public static function configure(Schema $schema): Schema
    {
        self::configureForm($schema);

        return $schema
            ->components([
                Select::make('content_id')
                    ->relationship('content', 'id')
                    ->searchable()
                    ->disabled(),
                Select::make('user_id')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->disabled(),
                Textarea::make('body')
                    ->required()
                    ->rows(6)
                    ->columnSpanFull(),
            ]);
    }
}
