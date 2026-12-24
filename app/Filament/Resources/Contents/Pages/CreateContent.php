<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Contents\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\CMS\Filament\Resources\Contents\ContentResource;
use Laraplate\Core\Filament\Utils\CreatesRecordFromFormState;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateContent extends CreateRecord
{
    use CreatesRecordFromFormState;
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ContentResource::class;
}
