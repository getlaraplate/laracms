<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Import\Dto\ImportContributorDto;
use Laraplate\CMS\Import\Support\ImportEntityNames;
use Laraplate\CMS\Import\Upserters\ContributorUpserter;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\RecordOrigin;
use Laraplate\Core\Services\DynamicContentsService;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['scout.driver' => 'null']);

    $contributor = new Contributor;

    if (! $contributor->getConnection()->getSchemaBuilder()->hasTable($contributor->getTable())) {
        $this->markTestSkipped('CMS contributor upserter tests require full schema.');
    }

    setupCMSEntities([EntityType::Contributors]);
    DynamicContentsService::reset();
});

it('reuses an existing contributor from another source when slug matches', function (): void {
    config(['cms.import.locale' => 'it']);
    app()->setLocale('it');

    $existing = Contributor::factory()->create(['name' => 'Redazione']);
    $existing->setTranslation('it', ['slug' => 'redazione', 'components' => []]);
    $existing->save();

    resolve(Laraplate\CMS\Import\Support\ExternalReferenceLocator::class)
        ->register($existing, 'naxos_api', 74);

    $dto = new ImportContributorDto(
        externalId: 12,
        name: 'Redazione',
        slug: 'redazione',
        components: [],
        sharedComponents: [],
        createdAt: null,
        updatedAt: null,
        deletedAt: null,
        sourceType: 'second_source',
        entityName: ImportEntityNames::CONTRIBUTORS,
        presetName: 'default',
    );

    $resolved_id = resolve(ContributorUpserter::class)->upsert($dto);

    expect($resolved_id)->toBe($existing->id)
        ->and(Contributor::query()->count())->toBe(1)
        ->and(RecordOrigin::query()
            ->where('referable_type', Contributor::class)
            ->where('referable_id', $existing->id)
            ->where('source_key', 'second_source')
            ->where('external_id', '12')
            ->exists())->toBeTrue();
});

it('reuses an existing contributor from another source when name is configured for dedup', function (): void {
    config([
        'cms.import.locale' => 'it',
        'cms.import.contributor_dedup_names' => ['Redazione'],
    ]);
    app()->setLocale('it');

    $existing = Contributor::factory()->create(['name' => 'Redazione']);
    $existing->setTranslation('it', ['slug' => 'redazione-naxos', 'components' => []]);
    $existing->save();

    resolve(Laraplate\CMS\Import\Support\ExternalReferenceLocator::class)
        ->register($existing, 'naxos_api', 74);

    $dto = new ImportContributorDto(
        externalId: 12,
        name: 'Redazione',
        slug: 'redazione-altro',
        components: [],
        sharedComponents: [],
        createdAt: null,
        updatedAt: null,
        deletedAt: null,
        sourceType: 'second_source',
        entityName: ImportEntityNames::CONTRIBUTORS,
        presetName: 'default',
    );

    $resolved_id = resolve(ContributorUpserter::class)->upsert($dto);

    expect($resolved_id)->toBe($existing->id)
        ->and(Contributor::query()->count())->toBe(1);
});

it('does not match contributors by name when they are not configured for dedup', function (): void {
    config([
        'cms.import.contributor_dedup_names' => ['Redazione'],
        'cms.import.default_contributor.name' => 'Redazione',
    ]);

    Contributor::factory()->create(['name' => 'Mario Rossi']);

    $matcher = resolve(Laraplate\CMS\Import\Support\ContributorMatcher::class);

    expect($matcher->findExisting('mario-rossi-b', 'Mario Rossi'))->toBeNull();
});

it('prefers slug identity over a stale origin mapping for the same external id', function (): void {
    config(['cms.import.locale' => 'it']);
    app()->setLocale('it');

    $matteo = Contributor::factory()->create(['name' => 'Matteo Prati']);
    $matteo->setTranslation('it', ['slug' => 'matteo-prati', 'components' => []]);
    $matteo->save();

    $eugenio = Contributor::factory()->create(['name' => 'Eugenio Raimondi']);
    $eugenio->setTranslation('it', ['slug' => 'eugenio-raimondi', 'components' => []]);
    $eugenio->save();

    resolve(Laraplate\CMS\Import\Support\ExternalReferenceLocator::class)
        ->register($matteo, 'naxos_api@naxos-liberta-it', 100);

    $dto = new ImportContributorDto(
        externalId: 100,
        name: 'Eugenio Raimondi',
        slug: 'eugenio-raimondi',
        components: [],
        sharedComponents: [],
        createdAt: null,
        updatedAt: null,
        deletedAt: null,
        sourceType: 'naxos_api@naxos-liberta-it',
        entityName: ImportEntityNames::CONTRIBUTORS,
        presetName: 'default',
    );

    $resolved_id = resolve(ContributorUpserter::class)->upsert($dto);

    expect($resolved_id)->toBe($eugenio->id)
        ->and(Contributor::query()->count())->toBe(2)
        ->and($matteo->fresh()->name)->toBe('Matteo Prati')
        ->and(RecordOrigin::query()
            ->where('referable_type', Contributor::class)
            ->where('referable_id', $eugenio->id)
            ->where('source_key', 'naxos_api@naxos-liberta-it')
            ->where('external_id', '100')
            ->exists())->toBeTrue();
});

it('reassigns a stale origin mapping when the incoming name already belongs to another contributor', function (): void {
    config(['cms.import.locale' => 'it']);
    app()->setLocale('it');

    $matteo = Contributor::factory()->create(['name' => 'Matteo Prati']);
    $matteo->setTranslation('it', ['slug' => 'matteo-prati', 'components' => []]);
    $matteo->save();

    $eugenio = Contributor::factory()->create(['name' => 'Eugenio Raimondi']);
    $eugenio->setTranslation('it', ['slug' => 'eugenio-raimondi', 'components' => []]);
    $eugenio->save();

    resolve(Laraplate\CMS\Import\Support\ExternalReferenceLocator::class)
        ->register($matteo, 'naxos_api@naxos-liberta-it', 100);

    $dto = new ImportContributorDto(
        externalId: 100,
        name: 'Eugenio Raimondi',
        slug: 'eugenio-raimondi-alt',
        components: [],
        sharedComponents: [],
        createdAt: null,
        updatedAt: null,
        deletedAt: null,
        sourceType: 'naxos_api@naxos-liberta-it',
        entityName: ImportEntityNames::CONTRIBUTORS,
        presetName: 'default',
    );

    $resolved_id = resolve(ContributorUpserter::class)->upsert($dto);

    expect($resolved_id)->toBe($eugenio->id)
        ->and($matteo->fresh()->name)->toBe('Matteo Prati');
});
