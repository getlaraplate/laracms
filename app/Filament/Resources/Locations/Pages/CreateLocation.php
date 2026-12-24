<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Locations\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\CMS\Filament\Resources\Locations\LocationResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateLocation extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = LocationResource::class;
}
