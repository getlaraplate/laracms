<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Entity;
use Laraplate\CMS\Models\Pivot\Presettable;
use Laraplate\CMS\Models\Preset;
use Laraplate\CMS\Models\Translations\ContentTranslation;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Create a bare Content row (no translations yet) against the default entity/preset,
 * mirroring the setup used across CMS search feature tests.
 */
function createSearchableContentShell(): Content
{
    setupCMSEntities([EntityType::Contents]);

    $entity = Entity::query()->where('name', 'contents')->firstOrFail();
    $preset = Preset::query()->where('entity_id', $entity->id)->where('name', 'default')->firstOrFail();
    $presettable = Presettable::query()
        ->where('entity_id', $entity->id)
        ->where('preset_id', $preset->id)
        ->whereNull('deleted_at')
        ->latest('version')
        ->firstOrFail();

    return Content::query()->create([
        'entity_id' => $entity->id,
        'presettable_id' => $presettable->id,
        'valid_from' => now(),
    ]);
}

it('indexes mono-language content that the runtime LocaleScope would otherwise hide', function (): void {
    // phpunit.xml forces APP_LOCALE=en for the test environment (the app's own
    // .env defaults to 'it'). Fixtures below key off the ACTUAL default locale,
    // not an assumption: the mono-language content has no translation in that
    // default locale, so it must be excluded from LocaleScope-filtered runtime
    // queries but still picked up by the unscoped Scout import query.
    $defaultLocale = config('app.locale');
    $otherLocale = $defaultLocale === 'it' ? 'en' : 'it';

    $monoLanguage = createSearchableContentShell();

    ContentTranslation::query()->create([
        'content_id' => $monoLanguage->id,
        'locale' => $otherLocale,
        'title' => 'Mono-language title',
        'slug' => Str::slug('Mono-language title'),
        'components' => [],
    ]);

    $bilingual = createSearchableContentShell();

    ContentTranslation::query()->create([
        'content_id' => $bilingual->id,
        'locale' => $defaultLocale,
        'title' => 'Default locale title',
        'slug' => Str::slug('Default locale title'),
        'components' => [],
    ]);

    ContentTranslation::query()->create([
        'content_id' => $bilingual->id,
        'locale' => $otherLocale,
        'title' => 'Other locale title',
        'slug' => Str::slug('Other locale title'),
        'components' => [],
    ]);

    // Exercise the real Scout bulk-import path (Laravel\Scout\Searchable::makeAllSearchableQuery(),
    // public static, not overridden anywhere in this app) rather than re-invoking the
    // makeAllSearchableUsing() hook directly. Scout builds the query via
    // newQuery()->when(true, fn ($query) => $self->makeAllSearchableUsing($query))->orderBy(...),
    // discarding the closure's return value and relying on withoutGlobalScope() mutating the
    // builder in place — so this proves the hook still takes effect through that exact call
    // shape, not just when its return value is used directly.
    $importQuery = Content::makeAllSearchableQuery();

    expect($importQuery->pluck('id'))->toContain($monoLanguage->id)
        ->and($importQuery->pluck('id'))->toContain($bilingual->id)
        ->and(Content::query()->pluck('id'))->not->toContain($monoLanguage->id)
        ->and(Content::query()->pluck('id'))->toContain($bilingual->id);
});
