<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Categories;

use BackedEnum;
use Coolsam\Modules\Resource;
// use Filament\Resources\Resource;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\CMS\Filament\Resources\Categories\Pages\CreateCategory;
use Laraplate\CMS\Filament\Resources\Categories\Pages\EditCategory;
use Laraplate\CMS\Filament\Resources\Categories\Pages\ListCategories;
use Laraplate\CMS\Filament\Resources\Categories\Schemas\CategoryForm;
use Laraplate\CMS\Filament\Resources\Categories\Tables\CategoriesTable;
use Laraplate\CMS\Models\Category;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Override;
use UnitEnum;

final class CategoryResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Category::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'cms.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 4;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'cms/categories';
    }

    /**
     * Categories are a role over the taxonomies table, so they are named after the role.
     */
    public static function getEntityLabelKey(): string
    {
        return 'cms.entities.categories';
    }

    public static function form(Schema $schema): Schema
    {
        return CategoryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CategoriesTable::configure($table)
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query->with([
                    'presettable.entity',
                    'presettable.preset',
                    'ancestors',
                ]),
            );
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
            'index' => ListCategories::route('/'),
            'create' => CreateCategory::route('/create'),
            'edit' => EditCategory::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
