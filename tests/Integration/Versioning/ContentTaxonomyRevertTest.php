<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CMS\Models\Category;
use Modules\CMS\Models\Content;
use Modules\CMS\Models\Tag;
use Modules\CMS\Tests\TestCase;
use Modules\Core\Casts\SettingTypeEnum;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Enums\RevertMode;
use Modules\Core\Models\Setting;
use Modules\Core\Services\PerModelSettingResolver;

uses(TestCase::class, RefreshDatabase::class);

/*
 * A complete revert of a content restores the taxonomy of the revision it targets (D31, D56): the tags, categories,
 * locations and contributors that were linked then are linked again, and the links added since are removed.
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

it('restores the tags of an earlier revision and removes the tags added since', function (): void {
    $content = Content::factory()->create();
    $first = Tag::factory()->create();
    $second = Tag::factory()->create();
    $later = Tag::factory()->create();
    $content->tags()->attach([$first->getKey(), $second->getKey()]);
    $revision = (int) $content->currentRevision();

    $content->tags()->sync([$later->getKey()]);

    $report = $content->revertToRevision($revision, (int) $content->currentRevision(), RevertMode::Complete);

    expect($report->restoredRelations)->toContain('tags')
        ->and($content->fresh()->tags->modelKeys())->toEqualCanonicalizing([$first->getKey(), $second->getKey()]);
});

it('restores the categories of an earlier revision', function (): void {
    $content = Content::factory()->create();
    $kept = Category::factory()->create();
    $added = Category::factory()->create();
    $content->categories()->attach($kept->getKey());
    $revision = (int) $content->currentRevision();

    $content->categories()->attach($added->getKey());

    $content->revertToRevision($revision, (int) $content->currentRevision(), RevertMode::Complete);

    expect($content->fresh()->categories->modelKeys())->toBe([$kept->getKey()]);
});
