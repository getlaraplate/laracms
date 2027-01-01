<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Templates;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\CMS\Filament\Resources\Templates\Pages\CreateTemplate;
use Laraplate\CMS\Filament\Resources\Templates\Pages\EditTemplate;
use Laraplate\CMS\Filament\Resources\Templates\Pages\ListTemplates;
use Laraplate\CMS\Filament\Resources\Templates\Schemas\TemplateForm;
use Laraplate\CMS\Filament\Resources\Templates\Tables\TemplatesTable;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Models\Template;
use Override;
use UnitEnum;

final class TemplateResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Template::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCodeBracket;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'cms.navigation.main';

    #[Override]
    protected static ?int $navigationSort = 9;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'cms/templates';
    }

    public static function form(Schema $schema): Schema
    {
        return TemplateForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TemplatesTable::configure($table);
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
            'index' => ListTemplates::route('/'),
            'create' => CreateTemplate::route('/create'),
            'edit' => EditTemplate::route('/{record}/edit'),
        ];
    }
}
