<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Presets\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\CMS\Filament\Resources\Presets\PresetResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreatePreset extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = PresetResource::class;
}
