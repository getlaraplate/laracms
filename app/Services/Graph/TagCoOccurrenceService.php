<?php

declare(strict_types=1);

namespace Laraplate\CMS\Services\Graph;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Laraplate\CMS\Models\Content;
use Laraplate\Core\Cache\CacheManager;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Tag;

/**
 * Builds the tag adjacency graph: tags are nodes weighted by how many contents use
 * them, and two tags are joined by an edge weighted by how many contents they share.
 * This is what the graph widget renders and the graph facet selector navigates —
 * "pick a tag, then the tags that co-occur with it".
 *
 * @phpstan-type GraphNode array{id: int, label: string, weight: int}
 * @phpstan-type GraphEdge array{source: int, target: int, weight: int}
 * @phpstan-type TagGraph array{nodes: list<GraphNode>, edges: list<GraphEdge>, truncated: bool}
 *
 * The result is cached for `cms.graph.cache_ttl_seconds` (default 600) under a key made of
 * `minCoOccurrence`, the node limit, the edge cap and the locale (labels are localized); the graph is not
 * scoped by tenant. Tag attach/detach is spread over several write paths, so staleness is
 * bounded by that short TTL rather than by invalidation. The aggregation is guarded by a
 * lock so a cold cache under load runs it once; a request that cannot get the lock in `cms.graph.lock_wait_seconds` builds uncached. Edges are capped at `cms.graph.max_edges`
 * (heaviest first) and `truncated` tells the client when the cap cut some off.
 */
final class TagCoOccurrenceService
{
    /**
     * @return TagGraph
     */
    public function graph(int $minCoOccurrence = 1, int $limit = 200): array
    {
        $ttl = (int) config('cms.graph.cache_ttl_seconds', 600);

        if ($ttl <= 0) {
            return $this->build($minCoOccurrence, $limit);
        }

        $key = CacheManager::key(
            'cms',
            'tag-graph',
            (string) $minCoOccurrence,
            (string) $limit,
            (string) max(1, (int) config('cms.graph.max_edges', 2000)),
            app()->getLocale(),
        );

        /** @var TagGraph|null $cached */
        $cached = Cache::get($key);

        if ($cached !== null) {
            return $cached;
        }

        try {
            return Cache::lock("{$key}:lock", 30)->block(max(1, (int) config('cms.graph.lock_wait_seconds', 10)), function () use ($key, $ttl, $minCoOccurrence, $limit): array {
                /** @var TagGraph|null $cached */
                $cached = Cache::get($key);

                if ($cached !== null) {
                    return $cached;
                }

                $graph = $this->build($minCoOccurrence, $limit);
                Cache::put($key, $graph, $ttl);

                return $graph;
            });
        } catch (LockTimeoutException) {
            return $this->build($minCoOccurrence, $limit);
        }
    }

    /**
     * @return TagGraph
     */
    private function build(int $minCoOccurrence, int $limit): array
    {
        $nodes = $this->nodes($limit);

        if ($nodes === []) {
            return ['nodes' => [], 'edges' => [], 'truncated' => false];
        }

        $allowed = array_column($nodes, 'id');
        $maxEdges = max(1, (int) config('cms.graph.max_edges', 2000));
        $edges = $this->edges($allowed, $minCoOccurrence, $maxEdges + 1);
        $truncated = $maxEdges < count($edges);

        return [
            'nodes' => $nodes,
            'edges' => $truncated ? array_slice($edges, 0, $maxEdges) : $edges,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return list<GraphNode>
     */
    private function nodes(int $limit): array
    {
        $taggables = CoreTables::Taggables->value;

        /** @var Collection<int, object{tag_id: int|string, weight: int|string}> $rows */
        $rows = (new Tag)->getConnection()->query()
            ->from($taggables)
            ->where("{$taggables}.taggable_type", Content::class)
            ->groupBy("{$taggables}.tag_id")
            ->orderByDesc('weight')
            ->orderBy("{$taggables}.tag_id")
            ->limit($limit)
            ->select("{$taggables}.tag_id")
            ->selectRaw("COUNT(DISTINCT {$taggables}.taggable_id) as weight")
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $labels = $this->labelsFor($rows->pluck('tag_id')->map(static fn (mixed $id): int => (int) $id)->all());

        return $rows->map(static fn (object $row): array => [
            'id' => (int) $row->tag_id,
            'label' => $labels[(int) $row->tag_id] ?? (string) $row->tag_id,
            'weight' => (int) $row->weight,
        ])->all();
    }

    /**
     * @param  list<int>  $allowedTagIds
     * @return list<GraphEdge>
     */
    private function edges(array $allowedTagIds, int $minCoOccurrence, int $limit): array
    {
        $taggables = CoreTables::Taggables->value;

        /** @var Collection<int, object{source: int|string, target: int|string, weight: int|string}> $rows */
        $rows = (new Tag)->getConnection()->query()
            ->from("{$taggables} as t1")
            ->join("{$taggables} as t2", static function (JoinClause $join): void {
                $join->on('t1.taggable_id', '=', 't2.taggable_id')
                    ->whereColumn('t1.taggable_type', '=', 't2.taggable_type')
                    ->whereColumn('t1.tag_id', '<', 't2.tag_id');
            })
            ->where('t1.taggable_type', Content::class)
            ->whereIn('t1.tag_id', $allowedTagIds)
            ->whereIn('t2.tag_id', $allowedTagIds)
            ->groupBy('t1.tag_id', 't2.tag_id')
            ->havingRaw('COUNT(DISTINCT t1.taggable_id) >= ?', [$minCoOccurrence])
            ->orderByDesc('weight')
            ->orderBy('t1.tag_id')
            ->orderBy('t2.tag_id')
            ->limit($limit)
            ->select(['t1.tag_id as source', 't2.tag_id as target'])
            ->selectRaw('COUNT(DISTINCT t1.taggable_id) as weight')
            ->get();

        unset($taggables);

        return $rows->map(static fn (object $row): array => [
            'source' => (int) $row->source,
            'target' => (int) $row->target,
            'weight' => (int) $row->weight,
        ])->all();
    }

    /**
     * Resolves tag labels from the translations table, preferring the active locale
     * then the fallback locale, so a tag hidden by the model's locale scope still
     * gets a name in the graph.
     *
     * @param  list<int>  $tagIds
     * @return array<int, string>
     */
    private function labelsFor(array $tagIds): array
    {
        if ($tagIds === []) {
            return [];
        }

        $translations = CoreTables::TagsTranslations->value;
        $locale = (string) app()->getLocale();
        $fallback = (string) config('app.fallback_locale', 'en');

        /** @var Collection<int, object{tag_id: int|string, locale: string, name: string}> $rows */
        $rows = (new Tag)->getConnection()->query()
            ->from($translations)
            ->whereIn("{$translations}.tag_id", $tagIds)
            ->select(["{$translations}.tag_id", "{$translations}.locale", "{$translations}.name"])
            ->get();

        $byTag = [];

        foreach ($rows as $row) {
            $tagId = (int) $row->tag_id;
            $byTag[$tagId][(string) $row->locale] = (string) $row->name;
        }

        $labels = [];

        foreach ($byTag as $tagId => $names) {
            $labels[$tagId] = $names[$locale] ?? $names[$fallback] ?? (string) reset($names);
        }

        return $labels;
    }
}
