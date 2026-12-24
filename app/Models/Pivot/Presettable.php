<?php

declare(strict_types=1);

namespace Laraplate\CMS\Models\Pivot;

use Laraplate\CMS\Models\Entity;
use Laraplate\CMS\Models\Preset;
use Laraplate\Core\Models\Pivot\Presettable as CorePresettable;
use Override;

final class Presettable extends CorePresettable
{
    #[Override]
    protected function presetModelClass(): string
    {
        return Preset::class;
    }

    #[Override]
    protected function entityModelClass(): string
    {
        return Entity::class;
    }
}
