<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Presets\Pages;

use Filament\Resources\Pages\EditRecord;
use Laraplate\CMS\Filament\Resources\Presets\PresetResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\Core\Filament\Utils\ReportsApprovalOutcome;
use Override;

final class EditPreset extends EditRecord
{
    use HasCloseOrCancelFormAction;
    use ReportsApprovalOutcome;

    #[Override]
    protected static string $resource = PresetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            self::approvalAwareDeleteAction(),
            self::approvalAwareForceDeleteAction(),
            self::approvalAwareRestoreAction(),
        ];
    }
}
