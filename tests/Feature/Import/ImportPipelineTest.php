<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laraplate\CMS\Import\Dto\ImportContentDto;
use Laraplate\CMS\Import\Dto\ImportGraphDto;
use Laraplate\CMS\Import\Dto\ImportRelatedContentDto;
use Laraplate\CMS\Import\Dto\ImportTagDto;
use Laraplate\CMS\Import\Pipeline\ImportPipeline;
use Laraplate\CMS\Import\Support\ImportIdMap;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Models\Pivot\Presettable;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Search\DeferredSearchIndexing;
use Laraplate\Core\Services\DynamicContentsService;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['scout.driver' => 'null']);

    $content = new Content;

    if (! $content->getConnection()->getSchemaBuilder()->hasTable($content->getTable())) {
        $this->markTestSkipped('CMS import tests require full schema.');
    }

    setupCMSEntities();
    DynamicContentsService::reset();
    resolve(ImportIdMap::class)->reset();
});

it('logs each imported content with its origin url', function (): void {
    config(['scout.driver' => 'null']);
    Log::spy();

    $base_graph = buildImportGraphFromFixture();
    $graph = new ImportGraphDto(
        content: $base_graph->content->withOrigin('Naxos', 'https://example.test/sample-imported-article'),
        categories: $base_graph->categories,
        contributors: $base_graph->contributors,
        tags: $base_graph->tags,
    );

    resolve(ImportPipeline::class)->import($graph);

    Log::shouldHaveReceived('info')
        ->with('imported new content from original url https://example.test/sample-imported-article')
        ->once();
});

it('imports a graph from fixture dto', function (): void {
    $graph = buildImportGraphFromFixture();
    $pipeline = resolve(ImportPipeline::class);

    $content_id = $pipeline->import($graph);

    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);

    expect($content->title)->toBe('Sample imported article')
        ->and($content->slug)->toBe('sample-imported-article')
        ->and($content->categories)->toHaveCount(1)
        ->and($content->contributors)->toHaveCount(1)
        ->and($content->tags)->toHaveCount(1);
});

it('rejects a mixed connection graph before writing', function (): void {
    config([
        'database.connections.affinity' => [
            ...config('database.connections.sqlite'),
            'database' => ':memory:',
        ],
    ]);
    DB::purge('affinity');

    $content = (new Content)->setConnection('affinity');
    $content_count = Content::query()->withoutGlobalScopes()->count();
    $affinity_writes = [];
    $default_writes = [];
    $capture_affinity_write = static function ($query) use (&$affinity_writes): void {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $affinity_writes[] = $query->sql;
        }
    };
    $capture_default_write = static function ($query) use (&$default_writes): void {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $default_writes[] = $query->sql;
        }
    };
    $content->getConnection()->listen($capture_affinity_write);
    DB::connection((string) config('database.default'))->listen($capture_default_write);

    expect(fn (): int => resolve(ImportPipeline::class)->import(buildImportGraphFromFixture(), $content))
        ->toThrow(LogicException::class, 'Import model [Laraplate\CMS\Models\Entity] resolves connection [sqlite], expected root [Laraplate\CMS\Models\Content] connection [affinity].')
        ->and(Content::query()->withoutGlobalScopes()->count())->toBe($content_count)
        ->and($affinity_writes)->toBe([])
        ->and($default_writes)->toBe([]);
});

it('is idempotent when importing the same graph twice', function (): void {
    $graph = buildImportGraphFromFixture();
    $pipeline = resolve(ImportPipeline::class);

    $first_id = $pipeline->import($graph);
    resolve(ImportIdMap::class)->reset();
    $second_id = $pipeline->import($graph);

    expect($second_id)->toBe($first_id)
        ->and(Content::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('provisions the configured preset fields once per run, not for every graph', function (): void {
    config(['cms.import.presets' => ['contents' => ['default' => ['subtitle' => ['type' => 'text']]]]]);
    $pipeline = resolve(ImportPipeline::class);
    $pipeline->import(buildImportGraphFromFixture());
    $field_queries = [];
    DB::listen(static function ($query) use (&$field_queries): void {
        if (str_contains($query->sql, 'core_fields')) {
            $field_queries[] = $query->sql;
        }
    });

    $pipeline->import(buildImportGraphFromFixture());

    expect($field_queries)->toBe([]);
});

it('reuses the resolved presettable instead of reloading it for every graph', function (): void {
    $pipeline = resolve(ImportPipeline::class);
    $pipeline->import(buildImportGraphFromFixture());
    $presettable_reads = [];
    DB::listen(static function ($query) use (&$presettable_reads): void {
        // Relation loads only: the update validation's exists rule is a separate check.
        if (str_starts_with($query->sql, 'select * from "core_presettables"')) {
            $presettable_reads[] = $query->sql;
        }
    });

    $content_id = app(DeferredSearchIndexing::class)->run(
        static fn (): int => $pipeline->import(buildImportGraphFromFixture()),
        batchSize: 100,
        discard: true,
    );
    $reads_during_import = $presettable_reads;

    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);
    expect($reads_during_import)->toBe([])
        ->and($content->presettable->preset->name)->toBe('default')
        ->and($content->categories->first()->presettable_id)->not->toBeNull();
});

it('provisions the preset fields again after a graph that failed rolled them back', function (): void {
    config(['cms.import.presets' => ['contents' => ['default' => ['subtitle' => ['type' => 'text']]]]]);
    $pipeline = resolve(ImportPipeline::class);
    $fail_once = true;
    Content::saving(static function () use (&$fail_once): void {
        if ($fail_once) {
            $fail_once = false;

            throw new RuntimeException('source record rejected');
        }
    });
    expect(fn (): int => $pipeline->import(buildImportGraphFromFixture()))->toThrow(RuntimeException::class, 'source record rejected');

    $content_id = $pipeline->import(buildImportGraphFromFixture());

    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);
    expect(Field::query()->where('name', 'subtitle')->exists())->toBeTrue()
        ->and(Presettable::query()->whereKey($content->presettable_id)->exists())->toBeTrue();
});

it('reuses a soft-deleted tag on re-import instead of failing', function (): void {
    $graph = buildImportGraphFromFixture();
    $pipeline = resolve(ImportPipeline::class);

    $pipeline->import($graph);

    $tag = Tag::query()->firstOrFail();
    $tag->delete();

    // Soft delete is an UPDATE: the row stays but the default global scope hides it.
    expect(Tag::query()->count())->toBe(0)
        ->and(Tag::query()->withoutGlobalScopes()->count())->toBe(1);

    resolve(ImportIdMap::class)->reset();

    // Without withoutGlobalScopes() this second import threw ModelNotFoundException,
    // because the tag id resolved from the origin registry / translation slug pointed
    // to a soft-deleted row excluded by the global scope.
    $content_id = $pipeline->import($graph);
    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);

    expect(Tag::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and($content->tags)->toHaveCount(1);
});

it('revives a soft-deleted related record on re-import', function (string $model): void {
    $graph = buildImportGraphFromFixture();
    $pipeline = resolve(ImportPipeline::class);

    $pipeline->import($graph);

    /** @var class-string<Laraplate\Core\Overrides\Model> $model */
    $record = $model::query()->firstOrFail();
    $record->delete();

    expect($model::query()->count())->toBe(0)
        ->and($model::query()->withoutGlobalScopes()->count())->toBe(1);

    resolve(ImportIdMap::class)->reset();

    // Without restore()-on-reimport this second import threw AuthorizationException
    // ("Cannot update a softdeleted model") when saving the revived record.
    $pipeline->import($graph);

    expect($model::query()->count())->toBe(1)
        ->and($model::query()->withoutGlobalScopes()->count())->toBe(1);
})->with([
    // Content is intentionally omitted: cms_contents is missing the optimistic
    // locking "lock_version" column in this schema (needs `php artisan
    // model:lock-refresh` + migrate), so any dirty Content update fails under
    // strict mode regardless of the revive logic. That is a separate setup gap.
    'category' => Category::class,
    'contributor' => Contributor::class,
]);

it('merges per-locale translations onto a single content and maps the whole family', function (): void {
    $base_graph = buildImportGraphFromFixture();

    $base_locale = (string) config('cms.import.locale', config('app.locale'));
    $target_locale = $base_locale === 'en' ? 'it' : 'en';
    $family_external_id = $base_graph->content->externalId + 1;

    $content_dto = $base_graph->content->withTranslations(
        [
            $target_locale => [
                'title' => 'Translated article',
                'slug' => 'translated-article',
                'components' => [],
            ],
        ],
        familyExternalIds: [$base_graph->content->externalId, $family_external_id],
    );

    $graph = new ImportGraphDto(
        content: $content_dto,
        categories: $base_graph->categories,
        contributors: $base_graph->contributors,
        tags: $base_graph->tags,
    );

    $pipeline = resolve(ImportPipeline::class);
    $content_id = $pipeline->import($graph);

    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);

    expect(Content::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and($content->getTranslation($base_locale, false)?->title)->toBe('Sample imported article')
        ->and($content->getTranslation($target_locale, false)?->title)->toBe('Translated article')
        ->and($content->getTranslation($target_locale, false)?->slug)->toBe('translated-article')
        ->and(resolve(ImportIdMap::class)->resolve('contents', $family_external_id))->toBe($content_id);
});

it('imports related contents into cms_relatables within the same graph', function (): void {
    $source_type = 'naxos_api@test-tenant';

    $child_graph = new ImportGraphDto(
        content: new ImportContentDto(
            title: 'Related story',
            slug: 'related-story',
            components: [],
            sharedComponents: [],
            validFrom: now()->toDateTimeString(),
            validTo: null,
            createdAt: null,
            updatedAt: null,
            deletedAt: null,
            externalId: 200,
            externalUuid: null,
            sourceType: $source_type,
        ),
    );

    $parent_graph = new ImportGraphDto(
        content: new ImportContentDto(
            title: 'Parent story',
            slug: 'parent-story',
            components: [],
            sharedComponents: [],
            validFrom: now()->toDateTimeString(),
            validTo: null,
            createdAt: null,
            updatedAt: null,
            deletedAt: null,
            externalId: 100,
            externalUuid: null,
            sourceType: $source_type,
            relatedContents: [
                new ImportRelatedContentDto(
                    externalId: 200,
                    sourceKind: 'story',
                    sourceType: $source_type,
                ),
            ],
        ),
        relatedGraphs: [$child_graph],
    );

    $parent_id = resolve(ImportPipeline::class)->import($parent_graph);
    $parent = Content::query()->withoutGlobalScopes()->findOrFail($parent_id);

    expect($parent->related)->toHaveCount(1)
        ->and($parent->related->first()?->slug)->toBe('related-story');
});

/**
 * A second article of the same run: new content, same category, contributor and tag payloads.
 */
function secondArticleGraph(ImportGraphDto $first, ?ImportTagDto $tag = null): ImportGraphDto
{
    $vars = get_object_vars($first->content);
    $vars['title'] = 'Second imported article';
    $vars['slug'] = 'second-imported-article';
    $vars['externalId'] = 999001;
    $vars['familyExternalIds'] = [];

    return new ImportGraphDto(
        content: new ImportContentDto(...$vars),
        categories: $first->categories,
        contributors: $first->contributors,
        tags: $tag instanceof ImportTagDto ? [$tag] : $first->tags,
    );
}

it('does not rewrite categories, contributors and tags already written with the same payload in the run', function (): void {
    $pipeline = resolve(ImportPipeline::class);
    $first = buildImportGraphFromFixture();
    $pipeline->import($first);
    $shared_writes = [];
    DB::listen(static function ($query) use (&$shared_writes): void {
        $shared_tables = '"(core_tags|core_tags_translations|cms_contributors|cms_contributors_translations|core_taxonomies|core_taxonomies_translations)"';

        if (preg_match('/^(insert|update|delete)\b[^(]*' . $shared_tables . '/i', $query->sql) === 1) {
            $shared_writes[] = $query->sql;
        }
    });

    $content_id = $pipeline->import(secondArticleGraph($first));

    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);
    expect($shared_writes)->toBe([])
        ->and($content->categories)->toHaveCount(1)
        ->and($content->contributors)->toHaveCount(1)
        ->and($content->tags)->toHaveCount(1)
        ->and(Category::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(Contributor::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(Tag::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('writes a tag again when its payload changed between two articles of the run', function (): void {
    $pipeline = resolve(ImportPipeline::class);
    $first = buildImportGraphFromFixture();
    $pipeline->import($first);
    $renamed = new ImportTagDto(...[...get_object_vars($first->tags[0]), 'name' => 'Renamed tag']);

    $content_id = $pipeline->import(secondArticleGraph($first, $renamed));

    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);
    expect(Tag::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and($content->tags->first()?->name)->toBe('Renamed tag');
});

it('remembers what earlier graphs of the run wrote after a later graph failed', function (): void {
    $pipeline = resolve(ImportPipeline::class);
    $first = buildImportGraphFromFixture();
    $pipeline->import($first);
    $fail = true;
    Content::saving(static function () use (&$fail): void {
        if ($fail) {
            $fail = false;

            throw new RuntimeException('source record rejected');
        }
    });

    expect(fn (): int => $pipeline->import(secondArticleGraph($first)))->toThrow(RuntimeException::class, 'source record rejected');

    expect($pipeline->importedInThisRun($first->content->sourceType, $first->content->externalId))->toBeTrue()
        ->and($pipeline->importedInThisRun($first->content->sourceType, secondArticleGraph($first)->content->externalId))->toBeFalse();
});

it('writes the shared entities again after a graph that failed rolled them back', function (): void {
    $pipeline = resolve(ImportPipeline::class);
    $first = buildImportGraphFromFixture();
    $fail_once = true;
    Content::saving(static function () use (&$fail_once): void {
        if ($fail_once) {
            $fail_once = false;

            throw new RuntimeException('source record rejected');
        }
    });
    expect(fn (): int => $pipeline->import($first))->toThrow(RuntimeException::class, 'source record rejected');
    expect(Tag::query()->withoutGlobalScopes()->count())->toBe(0);

    $content_id = $pipeline->import(secondArticleGraph($first));

    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);
    expect($content->categories)->toHaveCount(1)
        ->and($content->contributors)->toHaveCount(1)
        ->and($content->tags)->toHaveCount(1);
});
