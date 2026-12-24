<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Enums\ImportRecordDecision;
use Laraplate\CMS\Enums\ImportUpdateMode;
use Laraplate\CMS\Import\Dto\ImportCategoryDto;
use Laraplate\CMS\Import\Dto\ImportContentDto;
use Laraplate\CMS\Import\Dto\ImportContributorDto;
use Laraplate\CMS\Import\Dto\ImportGraphDto;
use Laraplate\CMS\Import\Dto\ImportLocationDto;
use Laraplate\CMS\Import\Dto\ImportRelatedContentDto;
use Laraplate\CMS\Import\Dto\ImportTagDto;
use Laraplate\CMS\Import\Pipeline\ImportPipeline;
use Laraplate\CMS\Import\Support\ExternalReferenceLocator;
use Laraplate\CMS\Import\Support\ImportIdMap;
use Laraplate\CMS\Import\Support\ImportRecordDecider;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Contracts\ICacheLabelIndex;
use Laraplate\Core\Models\RecordOrigin;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Tests\Stubs\Cache\RecordingLabelIndex;

/*
 * Baseline of the queries and cache flushes one graph costs. Later work on the
 * import must lower these numbers and never raise them. The graph has two
 * categories, one contributor, three tags, one location, two translations and
 * one related content. Numbers, never durations.
 */

uses(TestCase::class, RefreshDatabase::class);

const QUERY_COUNT_SOURCE = 'query_count@tenant';
const QUERY_COUNT_EXTERNAL_ID = 7001;

beforeEach(function (): void {
    config(['scout.driver' => 'null']);

    $content = new Content;

    if (! $content->getConnection()->getSchemaBuilder()->hasTable($content->getTable())) {
        $this->markTestSkipped('CMS import tests require full schema.');
    }

    setupCMSEntities();
    DynamicContentsService::reset();
    resolve(ImportIdMap::class)->reset();

    $this->labelIndex = new RecordingLabelIndex;
    $this->app->instance(ICacheLabelIndex::class, $this->labelIndex);
    $this->app->forgetInstance(ImportPipeline::class);
});

function queryCountGraph(?string $updated_at = '2026-11-01 10:00:00'): ImportGraphDto
{
    $base_locale = (string) config('cms.import.locale', config('app.locale'));
    $other_locale = $base_locale === 'en' ? 'it' : 'en';

    $categories = [
        queryCountCategory(7101, 'Politics'),
        queryCountCategory(7102, 'Economy'),
    ];

    $contributor = new ImportContributorDto(
        externalId: 7201,
        name: 'Giulia Rossi',
        slug: 'giulia-rossi',
        components: [],
        sharedComponents: [],
        createdAt: null,
        updatedAt: null,
        deletedAt: null,
        sourceType: QUERY_COUNT_SOURCE,
    );

    $tags = [
        queryCountTag(7301, 'Budget'),
        queryCountTag(7302, 'Taxes'),
        queryCountTag(7303, 'Parliament'),
    ];

    $location = new ImportLocationDto(
        name: 'Palazzo Ducale',
        slug: 'palazzo-ducale',
        externalId: 7401,
        sourceType: QUERY_COUNT_SOURCE,
        country: 'Italia',
    );

    $related = new ImportGraphDto(
        content: queryCountContent(7002, 'Related story', 'related-story', $updated_at),
    );

    $content = queryCountContent(
        QUERY_COUNT_EXTERNAL_ID,
        'Budget approved',
        'budget-approved',
        $updated_at,
        categories: [7101, 7102],
        contributors: [7201],
        tags: [7301, 7302, 7303],
        related: [new ImportRelatedContentDto(externalId: 7002, sourceKind: 'story', sourceType: QUERY_COUNT_SOURCE)],
    )->withTranslations([
        $other_locale => [
            'title' => 'Bilancio approvato',
            'slug' => 'bilancio-approvato',
            'components' => [],
        ],
    ]);

    return new ImportGraphDto(
        content: $content,
        categories: $categories,
        contributors: [$contributor],
        tags: $tags,
        locations: [$location],
        relatedGraphs: [$related],
    );
}

function queryCountCategory(int $external_id, string $name): ImportCategoryDto
{
    return new ImportCategoryDto(
        externalId: $external_id,
        name: $name,
        slug: mb_strtolower($name),
        parentExternalId: null,
        components: [],
        sharedComponents: [],
        isActive: true,
        orderColumn: 0,
        createdAt: null,
        updatedAt: null,
        deletedAt: null,
        sourceType: QUERY_COUNT_SOURCE,
    );
}

function queryCountTag(int $external_id, string $name): ImportTagDto
{
    return new ImportTagDto(
        externalId: $external_id,
        name: $name,
        slug: mb_strtolower($name),
        type: null,
        orderColumn: 0,
        createdAt: null,
        updatedAt: null,
        deletedAt: null,
        sourceType: QUERY_COUNT_SOURCE,
    );
}

/**
 * @param  list<int>  $categories
 * @param  list<int>  $contributors
 * @param  list<int>  $tags
 * @param  list<ImportRelatedContentDto>  $related
 */
function queryCountContent(
    int $external_id,
    string $title,
    string $slug,
    ?string $updated_at,
    array $categories = [],
    array $contributors = [],
    array $tags = [],
    array $related = [],
): ImportContentDto {
    return new ImportContentDto(
        title: $title,
        slug: $slug,
        components: [],
        sharedComponents: [],
        validFrom: '2026-11-01 00:00:00',
        validTo: null,
        createdAt: null,
        updatedAt: $updated_at,
        deletedAt: null,
        externalId: $external_id,
        externalUuid: null,
        sourceType: QUERY_COUNT_SOURCE,
        categoryExternalIds: $categories,
        contributorExternalIds: $contributors,
        tagExternalIds: $tags,
        relatedContents: $related,
    );
}

/**
 * Runs the callback and returns how many queries and cache flushes it cost.
 *
 * @return array{queries: int, flushes: int}
 */
function countImportCost(RecordingLabelIndex $index, Closure $callback): array
{
    $queries = 0;
    $listening = true;

    DB::listen(static function (QueryExecuted $query) use (&$queries, &$listening): void {
        if ($listening) {
            $queries++;
        }
    });

    $flushes_before = count($index->flushes);
    $callback();
    $listening = false;

    return ['queries' => $queries, 'flushes' => count($index->flushes) - $flushes_before];
}

/**
 * A new run of the same import: the run state is cleared as a new process would find it.
 */
function startNewImportRun(): ImportPipeline
{
    $pipeline = resolve(ImportPipeline::class);
    $pipeline->resetState();

    return $pipeline;
}

/**
 * What an importer does with one listed record in the default mode: decide, then
 * import only when the decision is to write.
 */
function decideAndImport(ImportPipeline $pipeline, ImportGraphDto $graph): ImportRecordDecision
{
    $decider = resolve(ImportRecordDecider::class);
    $check = $decider->decide(
        Content::class,
        $graph->content->sourceType,
        [$graph->content->externalId => $graph->content->updatedAt],
        ImportUpdateMode::Changed,
    )[$graph->content->externalId];
    $decision = $decider->afterMapping($check, $graph->content);

    if ($decision === ImportRecordDecision::Create || $decision === ImportRecordDecision::Update) {
        $pipeline->import($graph);
    }

    return $decision;
}

it('costs a fixed number of queries on a first import', function (): void {
    $cost = countImportCost($this->labelIndex, static fn (): int => resolve(ImportPipeline::class)->import(queryCountGraph()));

    expect($cost)->toBe(['queries' => 214, 'flushes' => 2]);
});

it('costs a fixed number of queries when the same payload is imported again', function (): void {
    resolve(ImportPipeline::class)->import(queryCountGraph());
    $pipeline = startNewImportRun();

    $cost = countImportCost($this->labelIndex, static fn (): int => $pipeline->import(queryCountGraph()));

    expect($cost)->toBe(['queries' => 115, 'flushes' => 2]);
});

it('costs a fixed number of queries when the guard skips a registered record', function (): void {
    resolve(ImportPipeline::class)->import(queryCountGraph());
    startNewImportRun();

    $cost = countImportCost($this->labelIndex, static fn (): bool => resolve(ExternalReferenceLocator::class)
        ->hasImportedRecord(Content::class, QUERY_COUNT_EXTERNAL_ID, QUERY_COUNT_SOURCE));

    expect($cost)->toBe(['queries' => 1, 'flushes' => 0]);
});

it('costs a fixed number of queries for a registered record whose source date did not change', function (): void {
    resolve(ImportPipeline::class)->import(queryCountGraph('2026-11-01 10:00:00'));
    $pipeline = startNewImportRun();

    $decision = null;
    $cost = countImportCost($this->labelIndex, static function () use ($pipeline, &$decision): void {
        $decision = decideAndImport($pipeline, queryCountGraph('2026-11-01 10:00:00'));
    });

    expect($decision)->toBe(ImportRecordDecision::Unchanged)
        ->and($cost)->toBe(['queries' => 3, 'flushes' => 0]);
});

it('costs a fixed number of queries for a newer source date on a record not edited locally', function (): void {
    resolve(ImportPipeline::class)->import(queryCountGraph('2026-11-01 10:00:00'));
    $pipeline = startNewImportRun();
    $this->travel(1)->hours();

    $decision = null;
    $cost = countImportCost($this->labelIndex, static function () use ($pipeline, &$decision): void {
        $decision = decideAndImport($pipeline, queryCountGraph('2026-11-02 10:00:00'));
    });

    expect($decision)->toBe(ImportRecordDecision::Update)
        ->and($cost)->toBe(['queries' => 118, 'flushes' => 2]);
});

it('costs a fixed number of queries for a newer source date on a record edited locally', function (): void {
    $content_id = resolve(ImportPipeline::class)->import(queryCountGraph('2026-11-01 10:00:00'));
    $this->travel(1)->hours();
    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);
    $content->setTranslation((string) config('cms.import.locale', config('app.locale')), [
        'title' => 'Budget approved, edited by the newsroom',
        'slug' => 'budget-approved',
        'components' => [],
    ]);
    $content->save();
    $pipeline = startNewImportRun();
    $this->travel(1)->hours();

    $decision = null;
    $cost = countImportCost($this->labelIndex, static function () use ($pipeline, &$decision): void {
        $decision = decideAndImport($pipeline, queryCountGraph('2026-11-02 10:00:00'));
    });

    expect($decision)->toBe(ImportRecordDecision::KeptLocally)
        ->and($cost)->toBe(['queries' => 3, 'flushes' => 0]);
});

it('links a related content imported before without writing it again, so its local edit survives', function (): void {
    startNewImportRun()->import(queryCountGraph('2026-11-01 10:00:00'));
    $origin = static fn (): ?RecordOrigin => RecordOrigin::query()->where('source_key', QUERY_COUNT_SOURCE)->where('external_id', '7002')->first();
    $related_id = (int) $origin()?->referable_id;

    expect($related_id)->toBeGreaterThan(0);

    $this->travel(1)->hours();
    $related = Content::query()->withoutGlobalScopes()->findOrFail($related_id);
    $related->translations()->update(['title' => 'Edited by an editor', 'updated_at' => now()]);
    $registered_before = $origin()?->only(['fingerprint', 'updated_at', 'source_updated_at']);
    $this->travel(1)->hours();

    $parent = queryCountGraph('2026-11-02 10:00:00');
    $graph = new ImportGraphDto(
        content: $parent->content,
        categories: $parent->categories,
        contributors: $parent->contributors,
        tags: $parent->tags,
        locations: $parent->locations,
        relatedGraphs: [new ImportGraphDto(content: queryCountContent(7002, 'Related story rewritten', 'related-story', '2026-11-02 10:00:00'))],
    );
    $parent_id = startNewImportRun()->import($graph);

    $titles = Content::query()->withoutGlobalScopes()->findOrFail($related_id)->translations()->pluck('title')->all();
    $linked = Content::query()->withoutGlobalScopes()->findOrFail($parent_id)->related()->pluck((new Content)->getQualifiedKeyName())->all();

    expect($titles)->toContain('Edited by an editor')
        ->and($titles)->not->toContain('Related story rewritten')
        ->and($origin()?->only(['fingerprint', 'updated_at', 'source_updated_at']))->toEqual($registered_before)
        ->and($linked)->toBe([$related_id]);
});
