<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Models\Location;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Services\PerModelSettingResolver;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The taxonomy links of a content are membership rows of its history (D31, D41, D42): a link made or removed writes a
 * row with `relation_path` = the relation and `subject_key` = the linked id, in the content's set. A raw query on a
 * pivot table writes nothing: that limit is pinned here so it is not relied on silently.
 */

beforeEach(function (): void {
    setupCMSEntities();

    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => PerModelSettingResolver::nameFor(CoreDatabaseSeeder::VERSIONING_NAME_PREFIX, (new Content)->getTable()),
        'value' => 'DIFF',
        'type' => SettingTypeEnum::Json,
        'group_name' => 'versioning',
        'description' => 'Versioning switched on for the test',
    ]);

    app(PerModelSettingResolver::class)->flush();
    Content::resetVersionStrategyCache();
});

/**
 * @return list<string>
 */
function membership_rows_of(Content $content, string $relation): array
{
    return Version::query()
        ->where('versionable_type', $content->getMorphClass())
        ->where('versionable_id', $content->getKey())
        ->where('relation_path', $relation)
        ->orderBy('id')
        ->get()
        ->map(static fn (Version $row): string => $row->change_type->value . ':' . $row->subject_key['id'])
        ->all();
}

it('records a category attached to a content as a created membership row', function (): void {
    $content = Content::factory()->create();
    $category = Category::factory()->create();
    $before = membership_rows_of($content, 'categories');

    $content->categories()->attach($category->getKey());

    expect(array_slice(membership_rows_of($content, 'categories'), count($before)))
        ->toBe(['created:' . $category->getKey()]);
});

it('records a category detached from a content as a deleted membership row', function (): void {
    $content = Content::factory()->create();
    $category = Category::factory()->create();
    $content->categories()->attach($category->getKey());
    $before = membership_rows_of($content, 'categories');

    $content->categories()->detach($category->getKey());

    expect(array_slice(membership_rows_of($content, 'categories'), count($before)))
        ->toBe(['deleted:' . $category->getKey()]);
});

it('records only the changed links of a category sync', function (): void {
    $content = Content::factory()->create();
    $kept = Category::factory()->create();
    $removed = Category::factory()->create();
    $added = Category::factory()->create();
    $content->categories()->attach([$kept->getKey(), $removed->getKey()]);
    $before = membership_rows_of($content, 'categories');

    $content->categories()->sync([$kept->getKey(), $added->getKey()]);

    expect(array_slice(membership_rows_of($content, 'categories'), count($before)))
        ->toEqualCanonicalizing(['created:' . $added->getKey(), 'deleted:' . $removed->getKey()]);
});

it('records a tag attached to a content keyed by the tag id', function (): void {
    $content = Content::factory()->create();
    $tag = Tag::factory()->create();
    $before = membership_rows_of($content, 'tags');

    $content->tags()->attach($tag->getKey());

    expect(array_slice(membership_rows_of($content, 'tags'), count($before)))
        ->toBe(['created:' . $tag->getKey()]);
});

it('records a tag linked across locales as a tags membership row', function (): void {
    $content = Content::factory()->create();
    $tag = Tag::factory()->create();
    $before = membership_rows_of($content, 'tags');

    $content->tagsAcrossLocales()->attach($tag->getKey());

    expect(array_slice(membership_rows_of($content, 'tags'), count($before)))
        ->toBe(['created:' . $tag->getKey()]);
});

it('records a location detached from a content even when the location is soft deleted', function (): void {
    $content = Content::factory()->create();
    $location = Location::factory()->create();
    $content->locations()->attach($location->getKey());
    $location->delete();
    $before = membership_rows_of($content, 'locations');

    $content->locations()->detach($location->getKey());

    expect(array_slice(membership_rows_of($content, 'locations'), count($before)))
        ->toBe(['deleted:' . $location->getKey()]);
});

it('records a contributor attached to a content as a created membership row', function (): void {
    $content = Content::factory()->create();
    $contributor = Contributor::factory()->create();
    $before = membership_rows_of($content, 'contributors');

    $content->contributors()->attach($contributor->getKey());

    expect(array_slice(membership_rows_of($content, 'contributors'), count($before)))
        ->toBe(['created:' . $contributor->getKey()]);
});

it('writes no membership row for a link inserted with a raw query on the pivot table', function (): void {
    $content = Content::factory()->create();
    $category = Category::factory()->create();
    $before = membership_rows_of($content, 'categories');

    DB::table(CMSTables::Categorizables->value)->insert([
        'content_id' => $content->getKey(),
        'taxonomy_id' => $category->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(membership_rows_of($content, 'categories'))->toBe($before);
});
