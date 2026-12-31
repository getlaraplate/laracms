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
use Laraplate\Core\Enums\RevertMode;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Versioning\Exceptions\RevertRefusedException;
use Laraplate\Core\Versioning\VersionEpochs;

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

afterEach(function (): void {
    $table = (new Content)->getTable();

    if (Schema::hasColumn($table, 'note_probe')) {
        Schema::table($table, function (Blueprint $table): void {
            $table->dropColumn('note_probe');
        });
    }

    app(VersionEpochs::class)->flush();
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

it('refuses a complete revert to a revision written under an earlier schema epoch', function (): void {
    $content = Content::factory()->create();
    $tag = Tag::factory()->create();
    $content->tags()->attach($tag->getKey());
    $revision = (int) $content->currentRevision();
    $content->tags()->detach($tag->getKey());

    // A new shape of the table is a new epoch: the links of the revision cannot be replayed against it (D13, D57).
    Schema::table((new Content)->getTable(), function (Blueprint $table): void {
        $table->string('note_probe')->nullable();
    });
    app(VersionEpochs::class)->flush();

    $reason = null;

    try {
        $content->revertToRevision($revision, (int) $content->currentRevision(), RevertMode::Complete);
    } catch (RevertRefusedException $exception) {
        $reason = $exception->reason;
    }

    expect($reason)->toBe(RevertRefusedException::EPOCH_CHANGED)
        ->and($content->fresh()->tags->modelKeys())->toBe([]);
});
