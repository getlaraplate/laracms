<?php

declare(strict_types=1);

use Laraplate\CMS\Import\Support\ImportIdMap;

it('remembers and resolves external to local ids', function (): void {
    $map = new ImportIdMap();

    $map->remember('contents', 42, 7);

    expect($map->resolve('contents', 42))->toBe(7)
        ->and($map->resolve('contents', 99))->toBeNull()
        ->and($map->resolveMany('contents', [42, 99]))->toBe([7]);
});

it('forgets only what the failed graph wrote and restores what it replaced', function (): void {
    $map = new ImportIdMap();
    $map->remember('contents', 1, 10, 'sqlite', 'feed');
    $map->markUpserted('tags', 5, 'sqlite', 'feed', 'old');

    $map->beginGraph();
    $map->beginGraph();
    $map->remember('contents', 2, 20, 'sqlite', 'feed');
    $map->remember('contents', 1, 11, 'sqlite', 'feed');
    $map->markUpserted('tags', 5, 'sqlite', 'feed', 'new');
    $map->commitGraph();
    $map->rollbackGraph();

    expect($map->resolve('contents', 1, 'sqlite', 'feed'))->toBe(10)
        ->and($map->resolve('contents', 2, 'sqlite', 'feed'))->toBeNull()
        ->and($map->isUpserted('tags', 5, 'sqlite', 'feed', 'old'))->toBeFalse();

    $map->remember('tags', 5, 50, 'sqlite', 'feed');

    expect($map->isUpserted('tags', 5, 'sqlite', 'feed', 'old'))->toBeTrue();
});

it('keeps what a committed graph wrote', function (): void {
    $map = new ImportIdMap();

    $map->beginGraph();
    $map->remember('contents', 2, 20, 'sqlite', 'feed');
    $map->commitGraph();
    $map->rollbackGraph();

    expect($map->resolve('contents', 2, 'sqlite', 'feed'))->toBe(20);
});
