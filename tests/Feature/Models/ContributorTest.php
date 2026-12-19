<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $contributor = new Contributor;

    if (
        ! $contributor->getConnection()->getSchemaBuilder()->hasColumn($contributor->getTable(), 'shared_components')
        || ! method_exists(Contributor::class, 'setTranslation')
    ) {
        $this->markTestSkipped('Contributor integration features require full Core runtime.');
    }

    setupCMSEntities([EntityType::Contributors, EntityType::Contents]);

    $this->contributor = Contributor::factory()->create();
});

it('can be created with factory', function (): void {
    expect($this->contributor)->toBeInstanceOf(Contributor::class);
    expect($this->contributor->id)->not->toBeNull();
});

it('has fillable attributes', function (): void {
    $contributor = Contributor::factory()->create(['name' => 'John Doe']);

    expect($contributor->name)->toBe('John Doe');
});

it('has hidden attributes', function (): void {
    $contributor = Contributor::factory()->create();
    $contributorArray = $contributor->toArray();

    expect($contributorArray)->not->toHaveKey('user_id');
    expect($contributorArray)->not->toHaveKey('user');
    expect($contributorArray)->toHaveKey('created_at');
    expect($contributorArray)->toHaveKey('updated_at');
});

it('belongs to many contents', function (): void {
    $default_locale = config('app.locale');

    $content1 = Content::factory()->create();
    $content1->setTranslation($default_locale, ['title' => 'Article 1']);
    $content1->save();

    $content2 = Content::factory()->create();
    $content2->setTranslation($default_locale, ['title' => 'Article 2']);
    $content2->save();

    $this->contributor->contents()->attach([$content1->id, $content2->id]);

    expect($this->contributor->contents)->toHaveCount(2);
    expect($this->contributor->contents->pluck('title')->toArray())->toContain('Article 1', 'Article 2');
});

it('has dynamic contents trait', function (): void {
    expect(method_exists($this->contributor, 'getComponentsAttribute'))->toBeTrue();
    expect(method_exists($this->contributor, 'mergeComponentsValues'))->toBeTrue();
});

it('has multimedia trait', function (): void {
    expect(method_exists($this->contributor, 'addMedia'))->toBeTrue();
    expect(method_exists($this->contributor, 'getMedia'))->toBeTrue();
});

it('has tags trait', function (): void {
    expect(method_exists($this->contributor, 'attachTags'))->toBeTrue();
    expect(method_exists($this->contributor, 'detachTags'))->toBeTrue();
});

it('has versions trait', function (): void {
    expect(method_exists($this->contributor, 'versions'))->toBeTrue();
    expect(method_exists($this->contributor, 'createVersion'))->toBeTrue();
});

it('has soft deletes trait', function (): void {
    // A locale translation is required to pass the LocaleScope global filter on queries.
    $this->contributor->setTranslation(config('app.locale'), ['slug' => 'soft-delete-contributor']);
    $this->contributor->save();

    $this->contributor->delete();

    expect($this->contributor->trashed())->toBeTrue();
    expect(Contributor::withTrashed()->find($this->contributor->id))->not->toBeNull();
});

it('has validations trait', function (): void {
    expect(method_exists($this->contributor, 'getRules'))->toBeTrue();
});

it('can be created with specific attributes', function (): void {
    $contributor = Contributor::factory()->create(['name' => 'Jane Smith']);

    expect($contributor->name)->toBe('Jane Smith');
});

it('can be found by name', function (): void {
    $contributor = Contributor::factory()->create(['name' => 'Unique Contributor']);
    // A locale translation is required to pass the LocaleScope global filter on queries.
    $contributor->setTranslation(config('app.locale'), ['slug' => 'unique-contributor']);
    $contributor->save();

    $foundContributor = Contributor::query()->where('name', 'Unique Contributor')->first();

    expect($foundContributor->id)->toBe($contributor->id);
});

it('has proper timestamps', function (): void {
    $contributor = Contributor::factory()->create();

    expect($contributor->created_at)->toBeInstanceOf(Carbon\CarbonImmutable::class);
    expect($contributor->updated_at)->toBeInstanceOf(Carbon\CarbonImmutable::class);
});

it('can be serialized to array', function (): void {
    $contributor = Contributor::factory()->create([
        'name' => 'Test Contributor',
    ]);
    $contributorArray = $contributor->toArray();

    expect($contributorArray)->toHaveKey('id');
    expect($contributorArray)->toHaveKey('name');
    expect($contributorArray['name'])->toBe('Test Contributor');
});

it('can be restored after soft delete', function (): void {
    $contributor = Contributor::factory()->create();
    $contributor->delete();

    expect($contributor->trashed())->toBeTrue();

    $contributor->restore();

    expect($contributor->trashed())->toBeFalse();
});

it('can be permanently deleted', function (): void {
    $contributor = Contributor::factory()->create();
    $contributorId = $contributor->id;

    $contributor->forceDelete();

    expect(Contributor::withTrashed()->find($contributorId))->toBeNull();
});
