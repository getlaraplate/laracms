<?php

declare(strict_types=1);

use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;

uses(TestCase::class);

it('registers the six CMS types in order', function (): void {
    $types = array_map(
        static fn (TagTypeDefinition $definition): string => $definition->type,
        app(TagTypeRegistry::class)->all(),
    );

    expect($types)->toBe(['search', 'people', 'locations', 'organizations', 'topics', 'events']);
});

it('pins the icon pair of each CMS type', function (): void {
    $pairs = [];

    foreach (app(TagTypeRegistry::class)->all() as $definition) {
        $pairs[$definition->type] = [$definition->heroicon, $definition->lucide];
    }

    expect($pairs)->toBe([
        'search' => ['heroicon-o-magnifying-glass', 'Search'],
        'people' => ['heroicon-o-users', 'Users'],
        'locations' => ['heroicon-o-map-pin', 'MapPin'],
        'organizations' => ['heroicon-o-building-office', 'Building2'],
        'topics' => ['heroicon-o-hashtag', 'Hash'],
        'events' => ['heroicon-o-calendar', 'Calendar'],
    ]);
});

it('pins the label key of each CMS type', function (): void {
    $labelKeys = array_map(
        static fn (TagTypeDefinition $definition): string => $definition->labelKey,
        app(TagTypeRegistry::class)->all(),
    );

    expect($labelKeys)->toBe([
        'cms.tag_types.search',
        'cms.tag_types.people',
        'cms.tag_types.locations',
        'cms.tag_types.organizations',
        'cms.tag_types.topics',
        'cms.tag_types.events',
    ]);
});
