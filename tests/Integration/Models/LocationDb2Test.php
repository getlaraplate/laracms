<?php

declare(strict_types=1);

use Laraplate\CMS\Models\Location;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\Place;
use Laraplate\Core\Tests\Stubs\Database\Db2PretendConnection;
use MatanYadaev\EloquentSpatial\Objects\Point;

uses(TestCase::class);

it('never writes geolocation when a location point is set on Db2', function (): void {
    $sql = Db2PretendConnection::capture(static function (): void {
        $place = new Place(['city' => 'Milano']);
        $place->exists = true;
        $place->setAttribute('id', 7);
        $place->syncOriginal();

        $location = new Location();
        $location->setAttribute('place_id', 7);
        $location->setRelation('place', $place);

        Place::withoutEvents(static fn (): mixed => $location->setAttribute('geolocation', new Point(45.4, 9.1)));

        expect($place->latitude)->toBe(45.4)
            ->and($place->longitude)->toBe(9.1);
    });

    expect($sql)->not->toBeEmpty()
        ->and(mb_strtolower(implode("\n", $sql)))->not->toContain('geolocation');
});
