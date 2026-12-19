<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Unit\Filament\Utils;

use Laraplate\CMS\Filament\Utils\HasRecords;

final class CMSHasRecordsTraitHarness extends CMSFilamentHarnessBase
{
    use HasRecords;

    /**
     * @return class-string
     */
    public static function getResource(): string
    {
        return FakeContentFilamentResource::class;
    }
}
