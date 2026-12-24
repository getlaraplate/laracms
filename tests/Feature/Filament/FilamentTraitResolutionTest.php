<?php

declare(strict_types=1);

use Laraplate\CMS\Filament\Utils\HasRecords as CmsHasRecords;
use Laraplate\CMS\Filament\Utils\HasTable as CmsHasTable;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Filament\FilamentTraitResolver;
use Laraplate\Core\Filament\Utils\HasForm as CoreHasForm;

uses(TestCase::class);

it('gives generated CMS classes the CMS traits, and Core\'s where CMS defines none', function (): void {
    expect(FilamentTraitResolver::resolve('Laraplate\\CMS\\Filament\\Resources\\Tags\\Tables\\TagsTable', 'HasTable'))
        ->toBe(CmsHasTable::class)
        ->and(FilamentTraitResolver::resolve('Laraplate\\CMS\\Filament\\Resources\\Tags\\Pages\\ListTags', 'HasRecords'))
        ->toBe(CmsHasRecords::class)
        ->and(FilamentTraitResolver::resolve('Laraplate\\CMS\\Filament\\Resources\\Tags\\Schemas\\TagForm', 'HasForm'))
        ->toBe(CoreHasForm::class);
});
