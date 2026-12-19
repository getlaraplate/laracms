<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    /** @var TestCase $this */
    $user = user_class()::factory()->create();
    $this->actingAs($user);
});

it('geocode returns location data for valid query', function (): void {
    /** @var TestCase $this */
    Http::fake([
        'nominatim.openstreetmap.org/search*' => Http::response([
            [
                'address' => [
                    'road' => 'Via del Corso',
                    'house_number' => '1',
                    'city' => 'Rome',
                    'state' => 'Lazio',
                    'country' => 'Italy',
                    'postcode' => '00100',
                    'suburb' => 'Centro',
                ],
                'lat' => 41.9028,
                'lon' => 12.4964,
            ],
        ], 200),
    ]);

    $response = $this->getJson(route('cms.locations.geocode', [
        'q' => 'Rome',
    ]));

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'address',
                'city',
                'province',
                'country',
                'postcode',
                'zone',
            ],
        ]);
});

it('geocode returns null when no results found', function (): void {
    /** @var TestCase $this */
    Http::fake([
        'nominatim.openstreetmap.org/search*' => Http::response([], 200),
    ]);

    $response = $this->getJson(route('cms.locations.geocode', [
        'q' => 'NonExistentPlace',
    ]));

    $response->assertStatus(200)
        ->assertJson([
            'data' => null,
        ]);
});

it('geocode handles API errors gracefully', function (): void {
    /** @var TestCase $this */
    Http::fake([
        'nominatim.openstreetmap.org/search*' => Http::response([
            'error' => 'Invalid request',
        ], 400),
    ]);

    $response = $this->getJson(route('cms.locations.geocode', [
        'q' => 'Rome',
    ]));

    $response->assertStatus(200)
        ->assertJson([
            'data' => null,
        ]);
});

it('geocode validates required query parameter', function (): void {
    /** @var TestCase $this */
    $response = $this->getJson(route('cms.locations.geocode'));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['q']);
});

it('geocode validates minimum query length', function (): void {
    /** @var TestCase $this */
    $response = $this->getJson(route('cms.locations.geocode', [
        'q' => 'ab',
    ]));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['q']);
});

it('geocode requires authentication', function (): void {
    /** @var TestCase $this */
    $this->app['auth']->guard()->forgetUser();
    $this->flushSession();

    $response = $this->getJson(route('cms.locations.geocode', [
        'q' => 'Rome',
    ]));

    $response->assertStatus(401);
});

it('geocode maps geocoding exceptions to response error payload', function (): void {
    /** @var TestCase $this */
    Http::fake(static function (): never {
        throw new RuntimeException('upstream geocoder unavailable');
    });

    $response = $this->getJson(route('cms.locations.geocode', [
        'q' => 'Rome',
    ]));

    $response->assertStatus(500)
        ->assertJsonPath('error', 'upstream geocoder unavailable');
});
