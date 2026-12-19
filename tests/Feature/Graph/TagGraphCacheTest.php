<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Tag;
use Laraplate\CMS\Services\Graph\TagCoOccurrenceService;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Cache\CacheManager;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    app()->setLocale('en');
    setupCMSEntities([EntityType::Contents]);
    Cache::flush();
    $this->actingAs(User::factory()->create());
});

function tag_graph_seed(int $tags = 3): void
{
    $ids = Tag::factory()->count($tags)->create()->pluck('id')->all();
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $content->tags()->sync($ids);
}

function tag_graph_taggable_queries(callable $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $count = collect(DB::getQueryLog())->filter(static fn (array $q): bool => str_contains((string) $q['query'], 'taggables'))->count();
    DB::disableQueryLog();

    return $count;
}

it('runs the aggregation once for two requests with the same parameters', function (): void {
    tag_graph_seed();
    $service = app(TagCoOccurrenceService::class);

    $first = tag_graph_taggable_queries(fn () => $service->graph(1, 50));
    $second = tag_graph_taggable_queries(fn () => $service->graph(1, 50));

    expect($first)->toBeGreaterThan(0)->and($second)->toBe(0);
});

it('keys the cache by every parameter that changes the result', function (): void {
    tag_graph_seed();
    $service = app(TagCoOccurrenceService::class);
    $service->graph(1, 50);

    expect(tag_graph_taggable_queries(fn () => $service->graph(2, 50)))->toBeGreaterThan(0)
        ->and(tag_graph_taggable_queries(fn () => $service->graph(1, 10)))->toBeGreaterThan(0);
});

it('does not leak labels across locales', function (): void {
    $tag = Tag::factory()->create();
    $tag->translations()->where('locale', 'en')->update(['name' => 'Cinema']);
    $tag->translations()->where('locale', 'it')->update(['name' => 'Cinema IT']);
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $content->tags()->sync([$tag->id]);
    $service = app(TagCoOccurrenceService::class);

    app()->setLocale('en');
    $en = $service->graph(1, 50)['nodes'][0]['label'];
    app()->setLocale('it');
    $it = $service->graph(1, 50)['nodes'][0]['label'];

    expect($en)->toBe('Cinema')->and($it)->toBe('Cinema IT');
});

it('builds uncached instead of failing when the lock cannot be taken', function (): void {
    config()->set('cms.graph.lock_wait_seconds', 1);
    tag_graph_seed();
    $key = CacheManager::key('cms', 'tag-graph', '1', '50', '2000', app()->getLocale());
    $held = Cache::lock("{$key}:lock", 30);
    expect($held->get())->toBeTrue();

    $graph = app(TagCoOccurrenceService::class)->graph(1, 50);

    expect($graph['nodes'])->not->toBeEmpty()->and(Cache::get($key))->toBeNull();
    $held->release();
});

it('caps the edges and signals the truncation', function (): void {
    config()->set('cms.graph.max_edges', 2);
    tag_graph_seed(4);

    $graph = app(TagCoOccurrenceService::class)->graph(1, 50);

    expect($graph['edges'])->toHaveCount(2)->and($graph['truncated'])->toBeTrue();
});

it('rejects maxNodes above 200 with a 422', function (): void {
    $this->getJson(route('cms.insights.tag-graph', ['maxNodes' => 1000]))->assertUnprocessable();
    $this->getJson(route('cms.insights.tag-graph', ['maxNodes' => 200]))->assertOk();
});
