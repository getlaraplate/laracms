<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Enums\ImportRecordDecision;
use Laraplate\CMS\Enums\ImportUpdateMode;
use Laraplate\CMS\Import\Dto\ImportContentDto;
use Laraplate\CMS\Import\Dto\ImportGraphDto;
use Laraplate\CMS\Import\Pipeline\ImportPipeline;
use Laraplate\CMS\Import\Support\ImportIdMap;
use Laraplate\CMS\Import\Support\ImportRecordDecider;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\RecordOrigin;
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

function deciderGraph(?string $updated_at, string $title = 'Sample imported article'): ImportGraphDto
{
    $graph = buildImportGraphFromFixture();
    $vars = get_object_vars($graph->content);
    $vars['updatedAt'] = $updated_at;
    $vars['title'] = $title;
    // The fixture dates validity from now(), which would change the payload once a test travels in time.
    $vars['validFrom'] = '2026-11-01 00:00:00';

    return new ImportGraphDto(
        content: new ImportContentDto(...$vars),
        categories: $graph->categories,
        contributors: $graph->contributors,
        tags: $graph->tags,
    );
}

function deciderImport(ImportGraphDto $graph): int
{
    $pipeline = resolve(ImportPipeline::class);
    $pipeline->resetState();

    return $pipeline->import($graph);
}

/**
 * @param  array<int, string|null>  $dates
 * @return array<int, ImportRecordDecision>
 */
function decide(array $dates, ImportUpdateMode $mode = ImportUpdateMode::Changed): array
{
    $source_type = deciderGraph(null)->content->sourceType;

    return array_map(
        static fn ($check): ImportRecordDecision => $check->decision,
        resolve(ImportRecordDecider::class)->decide(Content::class, $source_type, $dates, $mode),
    );
}

function deciderExternalId(): int
{
    return deciderGraph(null)->content->externalId;
}

it('decides to create a record the registry does not know', function (): void {
    expect(decide([deciderExternalId() => '2026-11-01 10:00:00']))->toBe([deciderExternalId() => ImportRecordDecision::Create]);
});

it('leaves a record alone when the source date did not change', function (): void {
    deciderImport(deciderGraph('2026-11-01 10:00:00'));

    expect(decide([deciderExternalId() => '2026-11-01 10:00:00']))->toBe([deciderExternalId() => ImportRecordDecision::Unchanged]);
});

it('compares source dates as instants, whatever their timezone', function (): void {
    deciderImport(deciderGraph('2026-11-01T10:00:00+00:00'));

    expect(decide([deciderExternalId() => '2026-11-01T12:00:00+02:00']))->toBe([deciderExternalId() => ImportRecordDecision::Unchanged])
        ->and(decide([deciderExternalId() => '2026-11-01T12:00:01+02:00']))->toBe([deciderExternalId() => ImportRecordDecision::Update]);
});

it('updates a record whose source date is newer and that nobody edited locally', function (): void {
    deciderImport(deciderGraph('2026-11-01 10:00:00'));
    $this->travel(1)->hours();

    expect(decide([deciderExternalId() => '2026-11-02 10:00:00']))->toBe([deciderExternalId() => ImportRecordDecision::Update]);
});

it('keeps a record edited locally after its last import', function (): void {
    $content_id = deciderImport(deciderGraph('2026-11-01 10:00:00'));
    $this->travel(1)->hours();
    Content::query()->withoutGlobalScopes()->whereKey($content_id)->update(['updated_at' => now()]);

    expect(decide([deciderExternalId() => '2026-11-02 10:00:00']))->toBe([deciderExternalId() => ImportRecordDecision::KeptLocally]);
});

it('keeps a record whose translation was edited locally after its last import', function (): void {
    $content_id = deciderImport(deciderGraph('2026-11-01 10:00:00'));
    $this->travel(1)->hours();
    $content = Content::query()->withoutGlobalScopes()->findOrFail($content_id);
    $content->translations()->update(['updated_at' => now()]);

    expect(decide([deciderExternalId() => '2026-11-02 10:00:00']))->toBe([deciderExternalId() => ImportRecordDecision::KeptLocally]);
});

it('asks to verify a record when the source gives no date or an unreadable one', function (?string $date): void {
    deciderImport(deciderGraph('2026-11-01 10:00:00'));

    expect(decide([deciderExternalId() => $date]))->toBe([deciderExternalId() => ImportRecordDecision::Verify]);
})->with([
    'no date' => [null],
    'unreadable date' => ['not a date'],
]);

it('verifies by fingerprint: the same payload is unchanged, a different one is updated or kept', function (): void {
    $content_id = deciderImport(deciderGraph(null));
    $decider = resolve(ImportRecordDecider::class);
    $source_type = deciderGraph(null)->content->sourceType;

    $check = $decider->decide(Content::class, $source_type, [deciderExternalId() => null], ImportUpdateMode::Changed)[deciderExternalId()];

    expect($decider->afterMapping($check, deciderGraph(null)->content))->toBe(ImportRecordDecision::Unchanged)
        ->and($decider->afterMapping($check, deciderGraph(null, 'A new title')->content))->toBe(ImportRecordDecision::Update);

    $this->travel(1)->hours();
    Content::query()->withoutGlobalScopes()->whereKey($content_id)->update(['updated_at' => now()]);
    $edited = $decider->decide(Content::class, $source_type, [deciderExternalId() => null], ImportUpdateMode::Changed)[deciderExternalId()];

    expect($decider->afterMapping($edited, deciderGraph(null)->content))->toBe(ImportRecordDecision::Unchanged)
        ->and($decider->afterMapping($edited, deciderGraph(null, 'A new title')->content))->toBe(ImportRecordDecision::KeptLocally);
});

it('leaves every registered record alone in skip mode', function (): void {
    deciderImport(deciderGraph('2026-11-01 10:00:00'));

    expect(decide([deciderExternalId() => '2026-11-02 10:00:00', 999 => null], ImportUpdateMode::Skip))
        ->toBe([deciderExternalId() => ImportRecordDecision::Skip, 999 => ImportRecordDecision::Create]);
});

it('rewrites every registered record in all mode, local edits included', function (): void {
    $content_id = deciderImport(deciderGraph('2026-11-01 10:00:00'));
    $this->travel(1)->hours();
    Content::query()->withoutGlobalScopes()->whereKey($content_id)->update(['updated_at' => now()]);

    $decider = resolve(ImportRecordDecider::class);
    $check = $decider->decide(Content::class, deciderGraph(null)->content->sourceType, [deciderExternalId() => '2026-11-01 10:00:00'], ImportUpdateMode::All)[deciderExternalId()];

    expect($check->decision)->toBe(ImportRecordDecision::Update)
        ->and($decider->afterMapping($check, deciderGraph(null)->content))->toBe(ImportRecordDecision::Update);
});

it('decides a whole list with a fixed number of queries', function (): void {
    deciderImport(deciderGraph('2026-11-01 10:00:00'));
    $count = static function (array $dates): int {
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });
        decide($dates);

        return $queries;
    };

    $one = $count([deciderExternalId() => '2026-11-02 10:00:00']);
    $many = $count([deciderExternalId() => '2026-11-02 10:00:00', ...array_fill_keys(range(1, 40), '2026-11-02 10:00:00')]);

    expect($one)->toBe(3)
        ->and($many)->toBe(3)
        ->and($count([123456 => null]))->toBe(1);
});

it('keeps every IN list of a long listing below the bound value limit of every driver', function (): void {
    $source_type = deciderGraph(null)->content->sourceType;
    $content = new Content;
    $ids = range(1, 1100);
    $now = now()->toDateTimeString();

    foreach (array_chunk($ids, 200) as $chunk) {
        RecordOrigin::query()->insert(array_map(static fn (int $id): array => [
            'referable_type' => $content->getMorphClass(),
            'referable_id' => 100000 + $id,
            'source_key' => $source_type,
            'external_id' => (string) $id,
            'source_updated_at' => '2026-11-01 10:00:00',
            'created_at' => $now,
            'updated_at' => $now,
        ], $chunk));
    }

    $largest = 0;
    DB::listen(static function (QueryExecuted $query) use (&$largest): void {
        $largest = max($largest, count($query->bindings));
    });

    $decisions = decide(array_fill_keys($ids, '2026-11-01 10:00:00'));

    expect($largest)->toBeLessThanOrEqual(510)
        ->and(array_values(array_unique(array_map(static fn (ImportRecordDecision $decision): string => $decision->name, $decisions))))->toBe(['Unchanged']);
});

it('resolves the update mode from the importer arguments', function (?string $update, mixed $force, bool $skip_existing, ImportUpdateMode $expected): void {
    expect(ImportUpdateMode::resolve($update, $force, $skip_existing))->toBe($expected);
})->with([
    'default' => [null, null, true, ImportUpdateMode::Changed],
    'explicit changed' => ['changed', null, true, ImportUpdateMode::Changed],
    'skip' => ['skip', null, true, ImportUpdateMode::Skip],
    'all' => ['all', null, true, ImportUpdateMode::All],
    'force is all' => [null, '1', true, ImportUpdateMode::All],
    'force wins over skip' => ['skip', true, true, ImportUpdateMode::All],
    'skip_existing off is all' => [null, null, false, ImportUpdateMode::All],
]);

it('rejects an unknown update mode', function (): void {
    ImportUpdateMode::resolve('sometimes', null, true);
})->throws(InvalidArgumentException::class, 'Unknown update mode [sometimes]. Use changed, skip or all.');
