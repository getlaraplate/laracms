<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Categories\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\CMS\Filament\Resources\Categories\CategoryResource;
use Laraplate\Core\Filament\Utils\CreatesRecordFromFormState;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateCategory extends CreateRecord
{
    use CreatesRecordFromFormState;
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = CategoryResource::class;
}
