<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('lists the tag types of the CMS translated in the request locale, at the address of Core and at the old one', function (string $address): void {
    /** @var TestCase $this */
    app()->setLocale('it');
    $this->actingAs(User::factory()->create());

    $response = $this->getJson($address);

    $response->assertOk()
        ->assertJsonCount(6, 'data')
        ->assertJsonPath('data.0', [
            'type' => 'search',
            'label' => 'Ricerca',
            'heroicon' => 'heroicon-o-magnifying-glass',
            'lucide' => 'Search',
        ]);
})->with(['/app/core/tag-types', '/app/cms/tag-types']);

it('keeps the name of the old route', function (): void {
    expect(route('cms.tag-types.index', absolute: false))->toBe('/app/cms/tag-types');
});

it('refuses a guest at the old address', function (): void {
    /** @var TestCase $this */
    $this->getJson('/app/cms/tag-types')->assertUnauthorized();
});
