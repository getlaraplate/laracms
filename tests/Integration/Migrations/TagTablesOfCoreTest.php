<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The tables of the tags are those of Core. A database that ran the create migrations the CMS had gets the tables of
 * Core empty, and keeps the old ones as they were.
 */

const OLD_TAG_TABLES = ['cms_tags', 'cms_tags_translations', 'cms_taggables'];

const TAG_TABLES_OF_CORE = ['core_tags', 'core_tags_translations', 'core_taggables'];

/**
 * @param  list<string>  $tables
 * @return array<string, bool>
 */
function tablesPresent(array $tables): array
{
    return array_combine($tables, array_map(static fn (string $table): bool => Schema::hasTable($table), $tables));
}

it('has the tag tables of Core and none of the CMS', function (): void {
    expect(tablesPresent(TAG_TABLES_OF_CORE))->each->toBeTrue()
        ->and(tablesPresent(OLD_TAG_TABLES))->each->toBeFalse();
});

it('creates the tag tables of Core on a database that ran the old migrations', function (): void {
    foreach (array_reverse(TAG_TABLES_OF_CORE) as $table) {
        Schema::drop($table);
    }

    DB::table('migrations')->whereIn('migration', [
        '2024_11_30_111503_create_tags_table',
        '2024_11_30_111505_create_taggables_table',
        '2025_01_17_232415_create_tags_translations_table',
    ])->delete();

    foreach ([
        '2024_11_30_111403_create_tags_table',
        '2024_11_30_111405_create_taggables_table',
        '2025_01_17_232315_create_tags_translations_table',
    ] as $migration) {
        DB::table('migrations')->insertOrIgnore(['migration' => $migration, 'batch' => 1]);
    }

    Schema::create('cms_tags', static function (Blueprint $table): void {
        $table->id();
        $table->string('type')->nullable();
    });
    Schema::create('cms_tags_translations', static function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tag_id');
        $table->string('locale');
        $table->string('name');
    });
    Schema::create('cms_taggables', static function (Blueprint $table): void {
        $table->unsignedBigInteger('tag_id');
        $table->string('taggable_type');
        $table->unsignedBigInteger('taggable_id');
    });

    $rows = [
        'cms_tags' => ['id' => 7, 'type' => 'genre'],
        'cms_tags_translations' => ['id' => 3, 'tag_id' => 7, 'locale' => 'en', 'name' => 'Jazz'],
        'cms_taggables' => ['tag_id' => 7, 'taggable_type' => 'Laraplate\CMS\Models\Content', 'taggable_id' => 1],
    ];

    foreach ($rows as $table => $row) {
        DB::table($table)->insert($row);
    }

    Artisan::call('migrate', ['--force' => true]);

    foreach ($rows as $table => $row) {
        expect(DB::table($table)->get()->map(static fn (object $stored): array => (array) $stored)->all())->toBe([$row]);
    }

    foreach (TAG_TABLES_OF_CORE as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});
