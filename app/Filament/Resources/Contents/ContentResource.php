<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Contents;

use BackedEnum;
use Coolsam\Modules\Resource;
// use Filament\Resources\Resource;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\CMS\Filament\Resources\Contents\Pages\CreateContent;
use Laraplate\CMS\Filament\Resources\Contents\Pages\EditContent;
use Laraplate\CMS\Filament\Resources\Contents\Pages\ListContents;
use Laraplate\CMS\Filament\Resources\Contents\Schemas\ContentForm;
use Laraplate\CMS\Filament\Resources\Contents\Tables\ContentsTable;
use Laraplate\CMS\Models\Content;
use Laraplate\Core\Filament\RelationManagers\MediaRelationManager;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Override;
use UnitEnum;

final class ContentResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Content::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencil;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'cms.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 2;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'cms/contents';
    }

    public static function form(Schema $schema): Schema
    {
        return ContentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ContentsTable::configure($table)
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query->with([
                    'presettable.entity',
                    'presettable.preset',
                    'media',
                    'translation',
                    'translations',
                ]),
            );
    }

    public static function getRelations(): array
    {
        return [
            MediaRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContents::route('/'),
            'create' => CreateContent::route('/create'),
            'edit' => EditContent::route('/{record}/edit'),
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
