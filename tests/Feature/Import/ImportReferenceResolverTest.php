<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Import\Dto\ImportContentDto;
use Laraplate\CMS\Import\Dto\ImportGraphDto;
use Laraplate\CMS\Import\Pipeline\ImportPipeline;
use Laraplate\CMS\Import\Support\ExternalReferenceLocator;
use Laraplate\CMS\Import\Support\ImportIdMap;
use Laraplate\CMS\Import\Support\ImportReferenceResolver;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Import\Support\RecordOriginRegistry;
use Laraplate\Core\Models\RecordOrigin;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Services\DynamicContentsService;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['scout.driver' => 'null']);

    $content = new Content;

    if (! $content->getConnection()->getSchemaBuilder()->hasTable($content->getTable())) {
        $this->markTestSkipped('CMS import reference tests require full schema.');
    }

    setupCMSEntities();
    DynamicContentsService::reset();
    resolve(ImportIdMap::class)->reset();
});

it('resolves imported records through the in-memory map before the origin registry', function (): void {
    $resolver = resolve(ImportReferenceResolver::class);

    $resolver->remember('tags', 4001, 99);

    expect($resolver->resolve('tags', Tag::class, 4001, 'fixture'))->toBe(99);
});

it('resolves imported records from core_record_origins when the map is empty', function (): void {
    $graph = buildImportGraphFromFixture();
    resolve(ImportPipeline::class)->import($graph);
    resolve(ImportIdMap::class)->reset();

    $resolver = resolve(ImportReferenceResolver::class);

    expect($resolver->resolve('contents', Content::class, 1001, 'fixture'))->toBeInt()
        ->and($resolver->resolve('categories', Category::class, 2001, 'fixture'))->toBeInt()
        ->and($resolver->resolve('contributors', Contributor::class, 3001, 'fixture'))->toBeInt()
        ->and($resolver->resolve('tags', Tag::class, 4001, 'fixture'))->toBeInt();
});

it('does not match unrelated business slugs before the origin registry', function (): void {
    $graph = buildImportGraphFromFixture();
    resolve(ImportPipeline::class)->import($graph);
    resolve(ImportIdMap::class)->reset();

    $existing_tag_id = resolve(ImportReferenceResolver::class)->resolve('tags', Tag::class, 4001, 'fixture');

    $unrelated_match = resolve(ImportReferenceResolver::class)->resolve(
        'tags',
        Tag::class,
        9999,
        'fixture',
    );

    expect($unrelated_match)->toBeNull()
        ->and(RecordOrigin::query()->where('referable_type', Tag::class)->where('external_id', '9999')->exists())->toBeFalse()
        ->and($existing_tag_id)->toBeInt();
});

it('looks up a record the registry does not know with one query', function (): void {
    $locator = resolve(ExternalReferenceLocator::class);
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $found = $locator->findImportedRecordId(Content::class, 9999, 'fixture');

    expect($found)->toBeNull()
        ->and($queries)->toBe(1);
});

it('tells from the run memory, without a query, which contents this run wrote, related ones included', function (): void {
    $related = buildImportGraphFromFixture();
    $vars = get_object_vars($related->content);
    $vars['externalId'] = 2002;
    $vars['slug'] = 'parent-of-the-fixture';
    $parent = new ImportGraphDto(content: new ImportContentDto(...$vars), relatedGraphs: [$related]);
    $pipeline = resolve(ImportPipeline::class);
    $pipeline->import($parent);
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    expect($pipeline->importedInThisRun('fixture', 2002))->toBeTrue()
        ->and($pipeline->importedInThisRun('fixture', 1001))->toBeTrue()
        ->and($pipeline->importedInThisRun('fixture', 9999))->toBeFalse()
        ->and($pipeline->importedInThisRun('another-source', 1001))->toBeFalse()
        ->and($queries)->toBe(0);

    $pipeline->resetState();

    expect($pipeline->importedInThisRun('fixture', 1001))->toBeFalse();
});

it('delegates persistent external identities to the Core registry', function (): void {
    $constructor = (new ReflectionClass(ExternalReferenceLocator::class))->getConstructor();
    $dependencies = collect($constructor?->getParameters() ?? [])
        ->map(static fn (ReflectionParameter $parameter): ?string => $parameter->getType() instanceof ReflectionNamedType
            ? $parameter->getType()->getName()
            : null)
        ->filter()
        ->values()
        ->all();

    expect($dependencies)->toContain(RecordOriginRegistry::class);
});

it('detects when a content origin is already registered', function (): void {
    $graph = buildImportGraphFromFixture();
    resolve(ImportPipeline::class)->import($graph);

    $locator = resolve(ExternalReferenceLocator::class);

    expect($locator->hasImportedRecord(Content::class, 1001, 'fixture'))->toBeTrue()
        ->and($locator->hasImportedRecord(Content::class, 9999, 'fixture'))->toBeFalse();
});

it('rejects a locator target whose class differs from the declared class before querying', function (): void {
    $locator = resolve(ExternalReferenceLocator::class);

    expect(fn () => $locator->findImportedRecordId(
        Content::class,
        1001,
        'fixture',
        new Contributor,
    ))->toThrow(LogicException::class, 'Declared import model');
});

it('isolates in-memory ids by connection and source identity', function (): void {
    $map = resolve(ImportIdMap::class);
    $map->remember('contents', 10, 101, 'sqlite', 'source-a');
    $map->remember('contents', 10, 202, 'affinity', 'source-a');
    $map->remember('contents', 10, 303, 'sqlite', 'source-b');

    expect($map->resolve('contents', 10, 'sqlite', 'source-a'))->toBe(101)
        ->and($map->resolve('contents', 10, 'affinity', 'source-a'))->toBe(202)
        ->and($map->resolve('contents', 10, 'sqlite', 'source-b'))->toBe(303);

    expect(fn (): ?int => $map->resolve('contents', 10))
        ->toThrow(LogicException::class, 'ambiguous without connection and source context');
});
