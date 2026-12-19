<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Tags\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\CMS\Filament\Resources\Tags\TagResource;
use Laraplate\CMS\Filament\Utils\HasRecords;
use Override;

final class ListTags extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = TagResource::class;
}
