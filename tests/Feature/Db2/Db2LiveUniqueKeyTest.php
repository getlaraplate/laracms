<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Translations\TagTranslation;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    setupCMSEntities();
});

/*
| The live unique key of tags_translations (locale, slug) holds over live rows only: deleted rows with the same locale
| and slug pile up, a second live one is refused, and so is the restore of a deleted one while a live one exists. On
| Db2 the key is (locale, slug, live_key), with live_key 0 on a live row and the row id on a deleted one. Every row
| has its own tag, since (tag_id, locale) is unique on its own.
*/

/**
 * The default-locale translation of a new tag, named and slugged `Jazz` / `jazz`.
 */
function db2_live_key_translation(): TagTranslation
{
    $locale = LocaleContext::getDefault();
    $tag = Tag::factory()->create();
    $tag->setTranslation($locale, ['name' => 'Jazz', 'slug' => 'jazz']);
    $translation = TagTranslation::query()->where('tag_id', $tag->getKey())->where('locale', $locale)->sole();

    expect($translation->slug)->toBe('jazz');

    return $translation;
}

it('keeps deleted translations with the same locale and slug and refuses a second live one', function (): void {
    $first = db2_live_key_translation();
    $first->delete();
    $second = db2_live_key_translation();
    $second->delete();

    expect(TagTranslation::withTrashed()->whereKey([$first->getKey(), $second->getKey()])->count())->toBe(2);

    db2_live_key_translation();

    expect(fn (): TagTranslation => db2_live_key_translation())
        ->toThrow(UniqueConstraintViolationException::class);
})->group('db2');

it('refuses to restore a deleted translation while a live one has its locale and slug', function (): void {
    $deleted = db2_live_key_translation();
    $deleted->delete();
    db2_live_key_translation();

    expect(fn (): ?bool => TagTranslation::withTrashed()->findOrFail($deleted->getKey())->restore())
        ->toThrow(UniqueConstraintViolationException::class);
})->group('db2');
