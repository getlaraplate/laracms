<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Jobs\ReindexTaggedContentsJob;
use Laraplate\CMS\Jobs\ReindexTaggedContentsRangeJob;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Events\ModelRequiresIndexing;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Translations\TagTranslation;
use Laraplate\Core\Tests\Support\FakeVectorProfile;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    FakeVectorProfile::none();
    setupCMSEntities([EntityType::Contents]);
    config(['scout.chunk.searchable' => 2]);
});

/**
 * @return array{tag: Tag, contents: list<Content>}
 */
function tag_fan_out_fixture(int $contents): array
{
    $tag = Tag::factory()->create();
    $tag->translations()->forceDelete();

    foreach (['it', 'en', 'de'] as $locale) {
        $tag->translations()->create(['locale' => $locale, 'name' => 'Cinema ' . $locale, 'slug' => 'cinema-' . $locale]);
    }

    $created = [];

    foreach (range(1, $contents) as $ignored) {
        $content = Content::factory()->create();
        $content->tags()->sync([$tag->id]);
        $created[] = $content;
    }

    return ['tag' => $tag, 'contents' => $created];
}

it('queues a single parent job when a tag is renamed in three locales', function (): void {
    ['tag' => $tag] = tag_fan_out_fixture(1);

    Queue::fake();

    foreach (TagTranslation::query()->where('tag_id', $tag->id)->get() as $translation) {
        $translation->update(['name' => 'Movies ' . $translation->locale]);
    }

    Queue::assertPushed(ReindexTaggedContentsJob::class, 1);
    expect(new ReindexTaggedContentsJob($tag->id))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and((new ReindexTaggedContentsJob($tag->id))->uniqueId())->toBe((string) $tag->id);
});

it('fans the parent out into ceil(n / chunk) range jobs covering every tagged content once', function (): void {
    ['tag' => $tag, 'contents' => $contents] = tag_fan_out_fixture(5);

    Queue::fake();
    (new ReindexTaggedContentsJob($tag->id))->handle();

    Queue::assertPushed(ReindexTaggedContentsRangeJob::class, 3);

    $ids = collect($contents)->map(static fn (Content $content): int => (int) $content->getKey())->sort()->values();
    $ranges = Queue::pushed(ReindexTaggedContentsRangeJob::class)->map(static fn (ReindexTaggedContentsRangeJob $job): array => [$job->fromKey, $job->toKey])->all();

    expect($ranges)->toBe([[$ids[0], $ids[1]], [$ids[2], $ids[3]], [$ids[4], $ids[4]]]);
});

it('re-sends only the tagged contents of its range', function (): void {
    ['tag' => $tag, 'contents' => $contents] = tag_fan_out_fixture(3);
    $untagged = Content::factory()->create();

    config(['scout.queue' => false]);
    Event::fake([ModelRequiresIndexing::class]);
    (new ReindexTaggedContentsRangeJob($tag->id, (int) $contents[0]->getKey(), (int) $untagged->getKey()))->handle();

    $sent = Event::dispatched(ModelRequiresIndexing::class)
        ->map(static fn (array $dispatched): int => (int) $dispatched[0]->model->getKey())
        ->unique()
        ->sort()
        ->values()
        ->all();
    $expected = collect($contents)->map(static fn (Content $content): int => (int) $content->getKey())->sort()->values()->all();

    expect($sent)->toBe($expected)->and($sent)->not->toContain((int) $untagged->getKey());
});

it('queues the range jobs on the connection of the parent', function (): void {
    ['tag' => $tag] = tag_fan_out_fixture(3);

    Queue::fake();
    $parent = new ReindexTaggedContentsJob($tag->id);
    $parent->onConnection('database');
    $parent->handle();

    Queue::assertPushed(ReindexTaggedContentsRangeJob::class, static fn (ReindexTaggedContentsRangeJob $job): bool => $job->connection === 'database');
});

it('bounds the uniqueness lock of the parent job to an hour', function (): void {
    expect(new ReindexTaggedContentsJob(1)->uniqueFor)->toBe(3600);
});
