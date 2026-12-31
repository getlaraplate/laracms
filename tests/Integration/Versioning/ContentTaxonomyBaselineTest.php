<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Jobs\PurgeVersionHistoryJob;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Versioning\VersionEpochs;

uses(TestCase::class, RefreshDatabase::class);

/*
 * A baseline is a whole-aggregate snapshot: after versioning is switched back on, or after the schema epoch of the
 * content changes, the first save writes the taxonomy links with the rest of the aggregate (D22, D33, D45).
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

afterEach(function (): void {
    $table = (new Content)->getTable();

    if (Schema::hasColumn($table, 'note_probe')) {
        Schema::table($table, function (Blueprint $table): void {
            $table->dropColumn('note_probe');
        });
    }

    app(VersionEpochs::class)->flush();
});

function cms_taxonomy_setting(): Setting
{
    return Setting::query()
        ->where('name', PerModelSettingResolver::nameFor(CoreDatabaseSeeder::VERSIONING_NAME_PREFIX, (new Content)->getTable()))
        ->firstOrFail();
}

function cms_taxonomy_set_value(Setting $setting, mixed $value): void
{
    $setting->setSkipValidation(true);
    $setting->setForcedApprovalUpdate(true);
    $setting->value = $value;
    $setting->save();

    app(PerModelSettingResolver::class)->flush();
    Content::resetVersionStrategyCache();
}

/**
 * The taxonomy rows of the latest baseline of a content, as `relation:subject id`, sorted.
 *
 * @return list<string>
 */
function cms_taxonomy_baseline_rows_of(Content $content): array
{
    $baseline = VersionSet::query()
        ->where('root_type', $content->getMorphClass())
        ->where('root_id', (string) $content->getKey())
        ->where('kind', VersionSetKind::Baseline->value)
        ->latest('id')
        ->firstOrFail();

    $rows = Version::query()
        ->where('version_set_id', $baseline->getKey())
        ->whereIn('relation_path', ['categories', 'tags', 'locations', 'contributors'])
        ->get()
        ->map(static fn (Version $row): string => $row->relation_path . ':' . $row->subject_key['id'])
        ->all();

    sort($rows);

    return $rows;
}

it('writes the taxonomy links in the baseline written after versioning is switched back on', function (): void {
    $content = Content::factory()->create();
    $tag = Tag::factory()->create();
    $category = Category::factory()->create();
    $content->tags()->attach($tag->getKey());
    $content->categories()->attach($category->getKey());

    $setting = cms_taxonomy_setting();
    cms_taxonomy_set_value($setting, false);
    app()->call([new PurgeVersionHistoryJob((new Content)->getTable(), $setting->name), 'handle']);
    cms_taxonomy_set_value($setting, VersionStrategy::DIFF->value);

    $content->forceFill(['slug' => 'after-switch'])->save();

    $expected = ['categories:' . $category->getKey(), 'tags:' . $tag->getKey()];
    sort($expected);

    expect(cms_taxonomy_baseline_rows_of($content))->toBe($expected);
});

it('writes the taxonomy links in the baseline written after the schema epoch of the content changed', function (): void {
    $content = Content::factory()->create();
    $tag = Tag::factory()->create();
    $content->tags()->attach($tag->getKey());

    Schema::table((new Content)->getTable(), function (Blueprint $table): void {
        $table->string('note_probe')->nullable();
    });
    app(VersionEpochs::class)->flush();

    $content->forceFill(['slug' => 'after-epoch'])->save();

    expect(cms_taxonomy_baseline_rows_of($content))->toBe(['tags:' . $tag->getKey()]);
});
