<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Contents\Pages;

use Filament\Resources\Pages\EditRecord;
use Laraplate\CMS\Filament\Resources\Contents\ContentResource;
use Laraplate\Core\Filament\Utils\GuardsAgainstStaleRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\Core\Filament\Utils\HasRecordLease;
use Laraplate\Core\Filament\Utils\ReportsApprovalOutcome;
use Override;

final class EditContent extends EditRecord
{
    use GuardsAgainstStaleRecord;
    use HasCloseOrCancelFormAction;
    use HasRecordLease;
    use ReportsApprovalOutcome;

    #[Override]
    protected static string $resource = ContentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            self::approvalAwareDeleteAction(),
            self::approvalAwareForceDeleteAction(),
            self::approvalAwareRestoreAction(),
        ];
    }
}
