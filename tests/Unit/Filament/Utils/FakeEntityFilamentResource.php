<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Unit\Filament\Utils;

use Laraplate\CMS\Models\Entity;

final class FakeEntityFilamentResource
{
    /**
     * @return class-string<Entity>
     */
    public static function getModel(): string
    {
        return Entity::class;
    }
}
