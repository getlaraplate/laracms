<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Tests\Stubs\Database\StoredClassNamesFixture;

uses(TestCase::class, RefreshDatabase::class)->group('engines');

/*
 * CMS's data migration rewrites the Laraplate class names stored in the morph type of the taggables. Application
 * values stay as they are, a second run changes nothing, and down() puts the old names back.
 */

function cms_stored_class_names_migration(): Migration
{
    return require base_path('Modules/CMS/database/migrations/2026_12_19_100000_rename_stored_cms_class_names.php');
}

beforeEach(function (): void {
    StoredClassNamesFixture::bindNamespace();
});

it('names a column the schema has', function (): void {
    expect(Schema::hasColumn('core_taggables', 'taggable_type'))->toBeTrue();
});

it('rewrites the taggable types, is idempotent and goes back', function (): void {
    $fixture = StoredClassNamesFixture::open(['core_taggables' => ['taggable_type']]);
    $original = ['Modules\\CMS\\Models\\Content', ...StoredClassNamesFixture::FOREIGN_VALUES];

    try {
        $fixture->seed('core_taggables', 'taggable_type', $original);
        $migration = cms_stored_class_names_migration();

        $migration->up();
        $forwarded = $fixture->values('core_taggables', 'taggable_type');
        $migration->up();

        expect($forwarded)->toBe(['Laraplate\\CMS\\Models\\Content', ...StoredClassNamesFixture::FOREIGN_VALUES])
            ->and($fixture->values('core_taggables', 'taggable_type'))->toBe($forwarded);

        $migration->down();

        expect($fixture->values('core_taggables', 'taggable_type'))->toBe($original);
    } finally {
        $fixture->close();
    }
});
