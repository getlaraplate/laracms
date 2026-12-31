<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Import\Pipeline\ImportPipeline;
use Laraplate\CMS\Import\Support\ImportIdMap;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Models\Location;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Cache\Labels\CacheLabel;
use Laraplate\Core\Contracts\ICacheLabelIndex;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Tests\Stubs\Cache\RecordingLabelIndex;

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

it('flushes every table a run can write in one flush call, after the run', function (): void {
    $index = new RecordingLabelIndex;
    $this->app->instance(ICacheLabelIndex::class, $index);
    $this->app->forgetInstance(ImportPipeline::class);

    resolve(ImportPipeline::class)->import(buildImportGraphFromFixture());

    $content = new Content;
    $expected_tables = array_values(array_unique([
        $content->getTable(),
        (new Category)->getTable(),
        (new Contributor)->getTable(),
        (new Tag)->getTable(),
        (new Location)->getTable(),
        $content->categories()->getTable(),
        $content->contributors()->getTable(),
        $content->tags()->getTable(),
        $content->locations()->getTable(),
        $content->related()->getTable(),
    ]));
    $expected = [];

    foreach ($expected_tables as $table) {
        $expected[] = CacheLabel::table($table);
        $expected[] = CacheLabel::rows($table);
    }

    expect(end($index->flushes))->toEqualCanonicalizing($expected);
});

/**
 * The flush calls that flush every table a run can write, as opposed to the labels of the records it wrote.
 */
function tableFlushCount(RecordingLabelIndex $index): int
{
    $contents_rows = CacheLabel::rows((new Content)->getTable());

    return count(array_filter($index->flushes, static fn (array $labels): bool => in_array($contents_rows, $labels, true)));
}

function recordingPipeline(): array
{
    $index = new RecordingLabelIndex;
    app()->instance(ICacheLabelIndex::class, $index);
    app()->forgetInstance(ImportPipeline::class);

    return [resolve(ImportPipeline::class), $index];
}

it('flushes the written tables after each graph outside a deferral scope', function (): void {
    [$pipeline, $index] = recordingPipeline();

    $pipeline->import(buildImportGraphFromFixture());
    $pipeline->import(buildImportGraphFromFixture());

    expect(tableFlushCount($index))->toBe(2);
});

it('flushes the written tables once, at the end of a deferral scope', function (): void {
    [$pipeline, $index] = recordingPipeline();
    $during = null;

    $result = $pipeline->deferTableFlush(static function () use ($pipeline, $index, &$during): string {
        $pipeline->import(buildImportGraphFromFixture());
        $pipeline->import(buildImportGraphFromFixture());
        $during = tableFlushCount($index);

        return 'done';
    });

    expect($result)->toBe('done')
        ->and($during)->toBe(0)
        ->and(tableFlushCount($index))->toBe(1);
});

it('still flushes the written tables when the run fails inside a deferral scope', function (): void {
    [$pipeline, $index] = recordingPipeline();

    expect(fn (): mixed => $pipeline->deferTableFlush(static function () use ($pipeline): never {
        $pipeline->import(buildImportGraphFromFixture());

        throw new RuntimeException('Source went away');
    }))->toThrow(RuntimeException::class, 'Source went away');

    expect(tableFlushCount($index))->toBe(1);
});

it('flushes nothing at the end of a deferral scope that imported nothing', function (): void {
    [$pipeline, $index] = recordingPipeline();

    $pipeline->deferTableFlush(static fn (): int => 0);

    expect($index->flushes)->toBe([]);
});
