<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Categories\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\CMS\Filament\Resources\Categories\CategoryResource;
use Laraplate\CMS\Filament\Utils\HasRecords;
use Override;

final class ListCategories extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = CategoryResource::class;
}
