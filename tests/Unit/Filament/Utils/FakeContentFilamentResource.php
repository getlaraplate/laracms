<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Unit\Filament\Utils;

use Laraplate\CMS\Models\Content;

final class FakeContentFilamentResource
{
    /**
     * @return class-string<Content>
     */
    public static function getModel(): string
    {
        return Content::class;
    }
}
