<?php

declare(strict_types=1);

namespace Laraplate\CMS\Actions\Locations;

use Laraplate\CMS\Models\Location;
use Laraplate\Core\Contracts\Geocoding\GeocodingResult;
use Laraplate\Core\Contracts\Geocoding\IGeocodingService;
use MatanYadaev\EloquentSpatial\Objects\Point;

final readonly class GeocodeLocationAction
{
    public function __construct(
        private IGeocodingService $geocodingService,
    ) {}

    /**
     * @return array<int, Location>|Location|null
     */
    public function __invoke(?string $query, ?string $city, ?string $province, ?string $country): array|Location|null
    {
        $result = $this->geocodingService->search($query ?? '', $city, $province, $country);

        if ($result === null) {
            return null;
        }

        if (is_array($result)) {
            return array_map($this->toLocation(...), $result);
        }

        return $this->toLocation($result);
    }

    private function toLocation(GeocodingResult $result): Location
    {
        $attributes = $result->toArray();
        $latitude = $attributes['latitude'] ?? null;
        $longitude = $attributes['longitude'] ?? null;
        unset($attributes['latitude'], $attributes['longitude']);

        $location = new Location()->fill($attributes);

        if (is_numeric($latitude) && is_numeric($longitude)) {
            $location->geolocation = new Point((float) $latitude, (float) $longitude);
        }

        return $location;
    }
}
