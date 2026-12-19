<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Templates\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\CMS\Filament\Resources\Templates\TemplateResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateTemplate extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = TemplateResource::class;
}
