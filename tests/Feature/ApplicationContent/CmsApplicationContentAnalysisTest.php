<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laraplate\CMS\ApplicationContent\CmsApplicationContentRetrievalProvider;
use Laraplate\CMS\ApplicationContent\CmsContentEvidenceProjector;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Entity;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\EvidenceEntity;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Search\DTOs\AdvancedSearchResult;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use Laraplate\Core\Search\Services\AdvancedSearchService;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\Crud\QueryBuilder;

uses(TestCase::class, RefreshDatabase::class);

function cms_analysis_content(string $title): Content
{
    setupCMSEntities([EntityType::Contents]);

    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $content->setTranslation('en', [
        'title' => $title,
        'slug' => Str::slug($title),
        'components' => ['content' => 'Body of ' . $title],
    ])->save();

    return $content->fresh();
}

/**
 * @param  list<Content>  $contents
 * @param  array<string, string>  $names
 */
function cms_analysis_tag(array $contents, string $type, array $names): void
{
    $tag = Tag::factory()->create(['type' => $type]);
    $tag->translations()->forceDelete();
    $tag->unsetRelation('translations');

    foreach ($names as $locale => $name) {
        $tag->setTranslation($locale, ['name' => $name, 'slug' => Str::slug($name)])->save();
    }

    foreach ($contents as $content) {
        $content->tagsAcrossLocales()->attach($tag->getKey());
    }
}

function cms_analysis_provider(?AdvancedSearchService $search = null): CmsApplicationContentRetrievalProvider
{
    return new CmsApplicationContentRetrievalProvider(
        $search ?? Mockery::mock(AdvancedSearchService::class),
        app(AuthorizationService::class),
        app(QueryBuilder::class),
        new CmsContentEvidenceProjector,
    );
}

it('forwards the variants to the search and drops a content the acl hides', function (): void {
    $visible = cms_analysis_content('Visible analysis');
    $hidden = cms_analysis_content('Hidden analysis');
    $variants = [new QueryVariant('rewording one', 'paraphrase')];
    $options = VariantFusionOptions::fromConfig();

    $search = Mockery::mock(AdvancedSearchService::class);
    $search->shouldReceive('search')
        ->once()
        ->withArgs(static fn (Model $model, string $query, int $page, int $perPage, ?FiltersGroup $filters = null, array $sort = [], mixed $matching = null, array $matchingOptions = [], mixed $mode = null, ?int $retries = null, ?string $withheld = null, mixed $hostRows = null, ?array $queryVariants = null, ?VariantFusionOptions $variantOptions = null): bool => $queryVariants === $variants
            && $variantOptions === $options
            && $perPage === 4)
        ->andReturn(new AdvancedSearchResult(
            hits: [
                ['id' => (string) $hidden->getKey(), 'score' => 0.9, 'source' => ['connection' => 'default']],
                ['id' => (string) $visible->getKey(), 'score' => 0.8, 'source' => ['connection' => 'default']],
            ],
            total: 2,
            page: 1,
            perPage: 4,
            totalPages: 1,
            meta: ['strategies' => ['keyword']],
        ));

    $result = cms_analysis_provider($search)->retrieveWithVariants(
        new ApplicationContentQuery('cms.contents', 'analysis', 'en', 3),
        $variants,
        $options,
        new ApplicationContentAuthorization('default.contents.select', new FiltersGroup([new Filter('id', $visible->getKey())])),
    );

    expect($result->hits)->toHaveCount(1)
        ->and($result->hits[0]->recordKey)->toBe($visible->getKey());
});

it('lists people and events of readable contents with counts and ignores other tag types', function (): void {
    $first = cms_analysis_content('First');
    $second = cms_analysis_content('Second');
    $hidden = cms_analysis_content('Hidden');

    cms_analysis_tag([$first, $second, $hidden], 'people', ['en' => 'Ada Lovelace', 'it' => 'Ada Lovelace IT']);
    cms_analysis_tag([$first], 'events', ['en' => 'Launch']);
    cms_analysis_tag([$first], 'topics', ['en' => 'Politics']);
    cms_analysis_tag([$first], 'search', ['en' => 'hidden-helper']);
    cms_analysis_tag([$hidden], 'events', ['en' => 'Secret event']);

    $authorization = new ApplicationContentAuthorization(
        'default.contents.select',
        new FiltersGroup([new Filter('id', [$first->getKey(), $second->getKey()], FilterOperator::In)]),
    );

    $entities = cms_analysis_provider()->evidenceEntities(
        [$first->getKey(), $second->getKey(), $hidden->getKey()],
        'it',
        $authorization,
    );

    expect(array_map(static fn (EvidenceEntity $entity): array => [$entity->name, $entity->type, $entity->count], $entities))
        ->toBe([['Ada Lovelace IT', 'people', 2], ['Launch', 'events', 1]]);
});

it('returns the configured perspectives of content entities only, skipping malformed entries', function (): void {
    setupCMSEntities([EntityType::Contents, EntityType::Categories]);
    Entity::query()->where('name', 'contents')->update(['name' => 'post']);
    config()->set('cms.analysis.perspectives', [
        'post' => [
            ['key' => 'politica', 'label' => 'Politica', 'description' => 'Political angle'],
            ['key' => 'bad'],
            ['key' => 'Politica', 'label' => 'Duplicate', 'description' => ''],
        ],
        'categories' => [['key' => 'x', 'label' => 'X', 'description' => '']],
    ]);

    $perspectives = cms_analysis_provider()->analysisPerspectives();

    expect($perspectives)->toHaveCount(1)
        ->and($perspectives[0]->key)->toBe('politica')
        ->and($perspectives[0]->label)->toBe('Politica');
});

it('returns no perspective when the setting is empty', function (): void {
    setupCMSEntities([EntityType::Contents]);
    config()->set('cms.analysis.perspectives', []);

    expect(cms_analysis_provider()->analysisPerspectives())->toBe([]);
});
