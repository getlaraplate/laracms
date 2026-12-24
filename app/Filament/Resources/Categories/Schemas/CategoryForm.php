<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Categories\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;

final class CategoryForm
{
    use HasForm;

    public static function configure(Schema $schema): Schema
    {
        return self::configureForm(
            $schema->components([
                TextInput::make('parent_id')
                    ->numeric(),
                TextInput::make('name')
                    ->required(),
                TextInput::make('slug')
                    ->required(),
                TextInput::make('components')
                    ->required()
                    ->rule('json'),
                TextInput::make('logo'),
                TextInput::make('logo_full'),
                Toggle::make('is_active')
                    ->required(),
                // A new category goes last whatever is typed (`sort_when_creating`), so the position is edited only
                // once the category exists.
                TextInput::make('order_column')
                    ->required()
                    ->numeric()
                    ->default(0)
                    ->hiddenOn('create')
                    ->helperText(__('cms.help.categoryPosition')),
                // Lock state is coordination metadata, not editable data: it is taken and
                // released through the lock actions, never by typing. `locked_user_id` used to
                // be rendered as a date picker because the column was wrongly declared a
                // timestamp, and `is_locked` is now computed rather than stored.
                DateTimePicker::make('valid_from')
                    ->required(),
                DateTimePicker::make('valid_to'),
            ]),
        );
    }
}
