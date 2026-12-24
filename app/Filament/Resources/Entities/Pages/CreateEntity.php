<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Entities\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\CMS\Filament\Resources\Entities\EntityResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateEntity extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = EntityResource::class;
}
