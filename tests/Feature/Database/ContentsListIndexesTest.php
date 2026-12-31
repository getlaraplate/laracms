<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Enums\CoreTables;

uses(TestCase::class, RefreshDatabase::class);

it('creates the contents list index on creation time and id', function (): void {
    expect(Schema::hasIndex(CMSTables::Contents->value, 'cms_contents_created_at_id_idx'))->toBeTrue();

    $indexed_columns = array_map(
        static fn (array $definition): array => $definition['columns'],
        Schema::getIndexes(CMSTables::Contents->value),
    );

    expect($indexed_columns)->toContain(['created_at', 'id']);
});

it('serves the tag translation lookup by locale and slug', function (): void {
    $indexed_columns = array_map(
        static fn (array $definition): array => $definition['columns'],
        Schema::getIndexes(CoreTables::TagsTranslations->value),
    );

    expect($indexed_columns)->toContain(['locale', 'slug']);
});
