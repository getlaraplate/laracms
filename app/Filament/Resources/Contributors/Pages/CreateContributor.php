<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Contributors\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\CMS\Filament\Resources\Contributors\ContributorResource;
use Laraplate\Core\Filament\Utils\CreatesRecordFromFormState;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateContributor extends CreateRecord
{
    use CreatesRecordFromFormState;
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ContributorResource::class;

    /**
     * @return list<string>
     */
    protected function guardedAttributesTheFormEdits(): array
    {
        return ['user_id'];
    }
}
