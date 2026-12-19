<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Comments\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\CMS\Filament\Resources\Comments\CommentResource;
use Laraplate\CMS\Filament\Utils\HasRecords;
use Override;

final class ListComments extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = CommentResource::class;
}
