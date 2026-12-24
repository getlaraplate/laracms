<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Locations\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\CMS\Filament\Resources\Locations\LocationResource;
use Laraplate\CMS\Filament\Utils\HasRecords;
use Override;

final class ListLocations extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = LocationResource::class;
}
