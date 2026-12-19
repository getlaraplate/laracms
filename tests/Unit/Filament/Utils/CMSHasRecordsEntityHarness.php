<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Unit\Filament\Utils;

use Laraplate\CMS\Filament\Utils\HasRecords;

final class CMSHasRecordsEntityHarness extends CMSFilamentHarnessBase
{
    use HasRecords;

    public static function getResource(): string
    {
        return FakeEntityFilamentResource::class;
    }
}
