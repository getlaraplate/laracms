<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Entities;

use BackedEnum;
use Filament\Panel;
// use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\CMS\Filament\Resources\Entities\Pages\CreateEntity;
use Laraplate\CMS\Filament\Resources\Entities\Pages\EditEntity;
use Laraplate\CMS\Filament\Resources\Entities\Pages\ListEntities;
use Laraplate\CMS\Filament\Resources\Entities\Schemas\EntityForm;
use Laraplate\CMS\Filament\Resources\Entities\Tables\EntitiesTable;
use Laraplate\CMS\Models\Entity;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Override;
use UnitEnum;

final class EntityResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Entity::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'cms.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 5;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'cms/entities';
    }

    public static function form(Schema $schema): Schema
    {
        return EntityForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EntitiesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEntities::route('/'),
            'create' => CreateEntity::route('/create'),
            'edit' => EditEntity::route('/{record}/edit'),
        ];
    }
}
