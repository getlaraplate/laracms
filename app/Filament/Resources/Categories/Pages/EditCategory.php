<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Categories\Pages;

use Filament\Resources\Pages\EditRecord;
use Laraplate\CMS\Filament\Resources\Categories\CategoryResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\Core\Filament\Utils\HasRecordLease;
use Laraplate\Core\Filament\Utils\ReportsApprovalOutcome;
use Override;

final class EditCategory extends EditRecord
{
    use HasCloseOrCancelFormAction;
    use HasRecordLease;
    use ReportsApprovalOutcome;

    #[Override]
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            self::approvalAwareDeleteAction(),
            self::approvalAwareForceDeleteAction(),
            self::approvalAwareRestoreAction(),
        ];
    }
}
