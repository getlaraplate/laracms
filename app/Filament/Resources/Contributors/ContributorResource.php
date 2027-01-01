<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Contributors;

use BackedEnum;
use Filament\Panel;
// use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\CMS\Filament\Resources\Contributors\Pages\CreateContributor;
use Laraplate\CMS\Filament\Resources\Contributors\Pages\EditContributor;
use Laraplate\CMS\Filament\Resources\Contributors\Pages\ListContributors;
use Laraplate\CMS\Filament\Resources\Contributors\Schemas\ContributorForm;
use Laraplate\CMS\Filament\Resources\Contributors\Tables\ContributorsTable;
use Laraplate\CMS\Models\Contributor;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;
use Override;
use UnitEnum;

final class ContributorResource extends Resource
{
    use HasTranslatedResourceLabels;
    use OpensDeletedRecords;

    #[Override]
    protected static ?string $model = Contributor::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'cms.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 1;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'cms/contributors';
    }

    public static function form(Schema $schema): Schema
    {
        return ContributorForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ContributorsTable::configure($table);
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
            'index' => ListContributors::route('/'),
            'create' => CreateContributor::route('/create'),
            'edit' => EditContributor::route('/{record}/edit'),
        ];
    }
}
