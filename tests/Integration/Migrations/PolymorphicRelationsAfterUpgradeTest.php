<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\CMS\Models\Tag;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Enums\CoreTables;

uses(TestCase::class, RefreshDatabase::class);

/*
 * A database written before the upgrade stores the old class names in its morph columns. Once the data migrations
 * of Core (media) and CMS (taggables) have run, the relations of a content find those rows again.
 *
 * The old names are data here, so the file carries the skip-file marker and the rename script leaves them alone.
 */

const POLYMORPHIC_UPGRADE_OLD_CONTENT_CLASS = 'Modules\\CMS\\Models\\Content';

const POLYMORPHIC_UPGRADE_MIGRATIONS = [
    'Modules/Core/database/migrations/2026_12_19_100000_rename_stored_core_class_names.php',
    'Modules/CMS/database/migrations/2026_12_19_100000_rename_stored_cms_class_names.php',
];

it('loads the media and tags stored under the old class name once the data migrations ran', function (): void {
    $content = createMinimalTestContentForComments();
    $tag = Tag::factory()->create();

    DB::table(CoreTables::Media->value)->insert([
        'model_type' => POLYMORPHIC_UPGRADE_OLD_CONTENT_CLASS,
        'model_id' => $content->id,
        'uuid' => (string) Str::uuid(),
        'collection_name' => 'default',
        'name' => 'cover',
        'file_name' => 'cover.jpg',
        'mime_type' => 'image/jpeg',
        'disk' => 'public',
        'size' => 1024,
        'manipulations' => '[]',
        'custom_properties' => '[]',
        'generated_conversions' => '[]',
        'responsive_images' => '[]',
        'order_column' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table(CMSTables::Taggables->value)->insert([
        'tag_id' => $tag->id,
        'taggable_type' => POLYMORPHIC_UPGRADE_OLD_CONTENT_CLASS,
        'taggable_id' => $content->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($content->fresh()?->media)->toHaveCount(0)
        ->and($content->fresh()?->tags)->toHaveCount(0);

    foreach (POLYMORPHIC_UPGRADE_MIGRATIONS as $path) {
        /** @var Migration $migration */
        $migration = require base_path($path);
        $migration->up();
    }

    $upgraded = $content->fresh();

    expect($upgraded?->media->pluck('file_name')->all())->toBe(['cover.jpg'])
        ->and($upgraded?->tags->pluck('id')->all())->toBe([$tag->id]);
});
