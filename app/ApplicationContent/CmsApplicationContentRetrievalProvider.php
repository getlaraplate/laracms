<?php

declare(strict_types=1);

namespace Laraplate\CMS\ApplicationContent;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Entity;
use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesAnalysisPerspectives;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesEvidenceEntities;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesPermissionModel;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Laraplate\Core\ApplicationContent\Data\AnalysisPerspective;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\ApplicationContent\Data\EvidenceEntity;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Translations\TagTranslation;
use Laraplate\Core\Search\DTOs\AdvancedSearchResult;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use Laraplate\Core\Search\Services\AdvancedSearchService;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\Crud\QueryBuilder;
use Override;
use Throwable;

final readonly class CmsApplicationContentRetrievalProvider implements ApplicationContentRetrievalProviderInterface, ProvidesAnalysisPerspectives, ProvidesEvidenceEntities, ProvidesPermissionModel, ProvidesVariantRetrieval
{
    public function __construct(
        private AdvancedSearchService $search,
        private AuthorizationService $authorization,
        private QueryBuilder $queryBuilder,
        private CmsContentEvidenceProjector $projector,
    ) {}

    #[Override]
    public function permissionModel(): string
    {
        return Content::class;
    }

    #[Override]
    public function descriptor(): ApplicationContentSourceDescriptor
    {
        $locales = array_values(array_unique(array_filter(
            array_merge(LocaleContext::getAvailable(), [LocaleContext::getDefault()]),
            static fn (mixed $locale): bool => is_string($locale)
                && preg_match('/^[a-z]{2,3}(?:[-_][A-Z]{2})?$/', $locale) === 1,
        )));
        sort($locales, SORT_STRING);

        return new ApplicationContentSourceDescriptor(
            source: 'cms.contents',
            module: 'cms',
            entity: 'contents',
            supportedLocales: array_slice($locales, 0, 20),
            capabilities: ['hybrid', 'lexical', 'locale', 'semantic'],
            intentCategories: ['application_content', 'cms', 'content'],
        );
    }

    #[Override]
    public function retrieve(
        ApplicationContentQuery $query,
        ApplicationContentAuthorization $authorization,
    ): ApplicationContentResult {
        return $this->retrieveRanked($query, $authorization, null, null);
    }

    #[Override]
    public function retrieveWithVariants(
        ApplicationContentQuery $query,
        array $variants,
        VariantFusionOptions $options,
        ApplicationContentAuthorization $authorization,
    ): ApplicationContentResult {
        return $this->retrieveRanked($query, $authorization, $variants, $options);
    }

    /**
     * @return list<EvidenceEntity>
     */
    #[Override]
    public function evidenceEntities(
        array $recordKeys,
        string $locale,
        ApplicationContentAuthorization $authorization,
    ): array {
        $keys = array_values(array_unique(array_map(static fn (int|string $key): string => (string) $key, $recordKeys)));

        if ($keys === []) {
            return [];
        }

        $default_locale = LocaleContext::getDefault();
        $counts = [];

        $contents = $this->authorizedQuery($authorization)
            ->whereKey($keys)
            ->with('tagsAcrossLocales.translations')
            ->get();

        foreach ($contents as $content) {
            $seen = [];

            foreach ($content->tagsAcrossLocales as $tag) {
                $type = $tag->type;

                if (! in_array($type, EvidenceEntity::TYPES, true)) {
                    continue;
                }

                $name = mb_trim($this->tagName($tag, $locale) ?? $this->tagName($tag, $default_locale) ?? '');
                $identity = $type . "\0" . $name;

                if ($name === '' || isset($seen[$identity])) {
                    continue;
                }

                $seen[$identity] = true;
                $counts[$identity] = ($counts[$identity] ?? 0) + 1;
            }
        }

        $entities = [];

        foreach ($counts as $identity => $count) {
            [$type, $name] = explode("\0", $identity, 2);
            $entities[] = new EvidenceEntity($name, $type, $count);
        }

        usort($entities, static fn (EvidenceEntity $a, EvidenceEntity $b): int => [$b->count, $a->name] <=> [$a->count, $b->name]);

        return array_slice($entities, 0, 20);
    }

    /**
     * @return list<AnalysisPerspective>
     */
    #[Override]
    public function analysisPerspectives(): array
    {
        $configured = config('cms.analysis.perspectives');

        if (! is_array($configured) || $configured === []) {
            return [];
        }

        $content_entities = Entity::query()
            ->where('type', EntityType::Contents->value)
            ->pluck('name')
            ->map(static fn (mixed $name): string => (string) $name)
            ->all();
        $perspectives = [];

        foreach ($configured as $entity => $entries) {
            if (! in_array((string) $entity, $content_entities, true) || ! is_array($entries)) {
                continue;
            }

            foreach ($entries as $entry) {
                if (! is_array($entry)
                    || ! is_string($entry['key'] ?? null)
                    || ! is_string($entry['label'] ?? null)
                    || ! is_string($entry['description'] ?? null)) {
                    continue;
                }

                try {
                    $perspective = new AnalysisPerspective($entry['key'], $entry['label'], $entry['description']);
                } catch (InvalidArgumentException) {
                    continue;
                }

                $perspectives[$perspective->key] ??= $perspective;
            }
        }

        return array_values($perspectives);
    }

    /**
     * @param  list<QueryVariant>|null  $variants
     */
    private function retrieveRanked(
        ApplicationContentQuery $query,
        ApplicationContentAuthorization $authorization,
        ?array $variants,
        ?VariantFusionOptions $options,
    ): ApplicationContentResult {
        $connection = (new Content)->getConnectionName() ?: 'default';
        $window = min(50, $query->limit + 1);
        $search_result = $this->advancedSearch($query, $authorization->filters, $variants, $options);
        $ranked = $this->rankedHits($search_result, $window, $connection);

        if ($ranked === []) {
            $search_result = $this->lexicalFallback($query, $authorization);
            $ranked = $this->rankedHits($search_result, $window, $connection);
        }

        $strategy = $this->strategy($search_result);
        $records = $this->rehydrate(array_keys($ranked), $authorization);
        $hits = [];

        foreach ($ranked as $record_id => $score) {
            $content = $records[$record_id] ?? null;

            if (! $content instanceof Content) {
                continue;
            }

            $hit = $this->projector->project($content, $query->locale, $strategy, $score);

            if ($hit !== null) {
                $hits[] = $hit;
            }
        }

        $truncated = $query->limit < count($hits);

        return new ApplicationContentResult(
            source: 'cms.contents',
            hits: array_slice($hits, 0, $query->limit),
            strategy: $strategy,
            truncated: $truncated,
        );
    }

    /**
     * @param  list<QueryVariant>|null  $variants
     */
    private function advancedSearch(
        ApplicationContentQuery $query,
        ?FiltersGroup $filters,
        ?array $variants,
        ?VariantFusionOptions $options,
    ): AdvancedSearchResult {
        try {
            return $this->search->search(
                model: new Content,
                query: $query->query,
                page: 1,
                perPage: min(50, $query->limit + 1),
                filters: $filters,
                variants: $variants,
                variantOptions: $options,
            );
        } catch (Throwable) {
            return AdvancedSearchResult::empty(1, min(50, $query->limit + 1), ['degraded' => ['lexical_fallback']]);
        }
    }

    private function lexicalFallback(
        ApplicationContentQuery $query,
        ApplicationContentAuthorization $authorization,
    ): AdvancedSearchResult {
        $database_query = $this->authorizedQuery($authorization);
        $default_locale = LocaleContext::getDefault();
        $locales = array_values(array_unique([$query->locale, $default_locale]));
        $needle = '%' . addcslashes($query->query, '\\%_') . '%';

        $database_query->whereHas('translations', static function (Builder $translations) use ($locales, $needle): void {
            $translations
                ->whereIn('locale', $locales)
                ->where('title', 'like', $needle);
        });

        $ids = $database_query
            ->orderBy((new Content)->qualifyColumn('id'))
            ->limit(min(50, $query->limit + 1))
            ->pluck((new Content)->qualifyColumn('id'))
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        $hits = [];

        foreach ($ids as $position => $id) {
            $hits[] = [
                'id' => $id,
                'score' => round(1 / ($position + 1), 6),
                'source' => ['connection' => (new Content)->getConnectionName() ?: 'default'],
            ];
        }

        return new AdvancedSearchResult(
            hits: $hits,
            total: count($hits),
            page: 1,
            perPage: min(50, $query->limit + 1),
            totalPages: $hits === [] ? 0 : 1,
            meta: ['strategies' => ['keyword'], 'degraded' => ['lexical_fallback']],
        );
    }

    /**
     * @param  list<string>  $recordIds
     * @return array<string, Content>
     */
    private function rehydrate(
        array $recordIds,
        ApplicationContentAuthorization $authorization,
    ): array {
        if ($recordIds === []) {
            return [];
        }

        return $this->authorizedQuery($authorization)
            ->whereKey($recordIds)
            ->with('translations')
            ->get()
            ->mapWithKeys(static fn (Content $content): array => [(string) $content->getKey() => $content])
            ->all();
    }

    /**
     * @return Builder<Content>
     */
    private function authorizedQuery(ApplicationContentAuthorization $authorization): Builder
    {
        $query = Content::query()->valid();

        $this->authorization->applyAclFiltersToQuery($query, $authorization->permissionName);

        if ($authorization->filters instanceof FiltersGroup) {
            $this->queryBuilder->applyFilters($query, $authorization->filters);
        }

        return $query;
    }

    private function tagName(Tag $tag, string $locale): ?string
    {
        $translation = $tag->translations->firstWhere('locale', $locale);

        return $translation instanceof TagTranslation && is_string($translation->name) ? $translation->name : null;
    }

    /**
     * @return array<string, float>
     */
    private function rankedHits(AdvancedSearchResult $result, int $limit, string $connection): array
    {
        $ranked = [];

        foreach ($result->hits as $hit) {
            $id = $hit['id'] ?? null;
            $score = $hit['score'] ?? null;
            $source = is_array($hit['source'] ?? null) ? $hit['source'] : [];

            if (! is_string($id)
                || $id === ''
                || ($source['connection'] ?? null) !== $connection
                || isset($ranked[$id])) {
                continue;
            }

            $ranked[$id] = is_numeric($score)
                ? max(0.0, min(1.0, (float) $score))
                : 0.0;

            if ($limit <= count($ranked)) {
                break;
            }
        }

        return $ranked;
    }

    private function strategy(AdvancedSearchResult $result): string
    {
        $strategies = is_array($result->meta['strategies'] ?? null)
            ? $result->meta['strategies']
            : [];

        if (in_array('hybrid', $strategies, true)
            || (in_array('keyword', $strategies, true) && in_array('vector', $strategies, true))) {
            return 'hybrid';
        }

        return in_array('vector', $strategies, true) ? 'semantic' : 'lexical';
    }
}
