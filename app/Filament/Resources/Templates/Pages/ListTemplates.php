<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Templates\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\CMS\Filament\Resources\Templates\TemplateResource;
use Laraplate\CMS\Filament\Utils\HasRecords;
use Override;

final class ListTemplates extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = TemplateResource::class;
}
