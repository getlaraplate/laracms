<?php

declare(strict_types=1);

use Laraplate\CMS\Filament\Utils\HasRecords as CmsHasRecords;
use Laraplate\CMS\Filament\Utils\HasTable as CmsHasTable;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Filament\FilamentTraitResolver;
use Laraplate\Core\Filament\Utils\HasForm as CoreHasForm;

uses(TestCase::class);

it('gives generated CMS classes the CMS traits, and Core\'s where CMS defines none', function (): void {
    expect(FilamentTraitResolver::resolve('Laraplate\\CMS\\Filament\\Resources\\Contributors\\Tables\\ContributorsTable', 'HasTable'))
        ->toBe(CmsHasTable::class)
        ->and(FilamentTraitResolver::resolve('Laraplate\\CMS\\Filament\\Resources\\Contributors\\Pages\\ListContributors', 'HasRecords'))
        ->toBe(CmsHasRecords::class)
        ->and(FilamentTraitResolver::resolve('Laraplate\\CMS\\Filament\\Resources\\Contributors\\Schemas\\ContributorForm', 'HasForm'))
        ->toBe(CoreHasForm::class);
});
