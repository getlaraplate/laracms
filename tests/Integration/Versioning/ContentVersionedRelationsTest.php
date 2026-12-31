<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Enums\RelationCoverage;
use Laraplate\Core\Enums\RelationOwnership;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Services\PerModelSettingResolver;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The four taxonomy relations are the versioned relations of a content, all reference relations with membership only
 * (D31). `related()` is not one of them: it stays outside the guarantee (D24).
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
 * @return list<Laraplate\Core\Versioning\Data\RelationDescriptor>
 */
function versioned_relations_of(Content $content): array
{
    $method = new ReflectionMethod(Content::class, 'versionedRelations');

    /** @var list<Laraplate\Core\Versioning\Data\RelationDescriptor> $descriptors */
    return $method->invoke($content);
}

it('declares the four taxonomy relations as complete reference relations with no pivot column', function (): void {
    $descriptors = versioned_relations_of(new Content);

    expect(array_map(static fn ($descriptor): string => $descriptor->relation, $descriptors))
        ->toBe(['categories', 'tags', 'locations', 'contributors'])
        ->and(array_unique(array_map(static fn ($descriptor): string => $descriptor->ownership->value, $descriptors)))
        ->toBe([RelationOwnership::Reference->value])
        ->and(array_unique(array_map(static fn ($descriptor): string => $descriptor->coverage->value, $descriptors)))
        ->toBe([RelationCoverage::Complete->value])
        ->and(array_filter(array_map(static fn ($descriptor): array => $descriptor->pivotColumns, $descriptors)))
        ->toBe([]);
});

it('does not version the related contents relation', function (): void {
    $relations = array_map(static fn ($descriptor): string => $descriptor->relation, versioned_relations_of(new Content));

    expect($relations)->not->toContain('related');
});

it('keeps the history of a deleted content free of the membership rows of its tags', function (): void {
    $content = Content::factory()->create();
    $tag = Tag::factory()->create();
    $content->tags()->attach($tag->getKey());

    $content->delete();

    $deleted_set_rows = Version::query()
        ->where('versionable_type', $content->getMorphClass())
        ->where('versionable_id', $content->getKey())
        ->where('relation_path', 'tags')
        ->where('change_type', 'deleted')
        ->count();

    expect($deleted_set_rows)->toBe(0);
});
