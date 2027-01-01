<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Unit\Filament\Utils;

use Illuminate\Database\Eloquent\Builder;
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

    /**
     * @return Builder<Content>
     */
    public static function getEloquentQuery(): Builder
    {
        return Content::query();
    }
}
