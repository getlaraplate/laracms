<?php

declare(strict_types=1);

namespace Laraplate\CMS\Http\Controllers;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Laraplate\CMS\Actions\Locations\GeocodeLocationAction;
use Laraplate\CMS\Http\Requests\GeocodeRequest;
use Laraplate\Core\Helpers\ResponseBuilder;

final class LocationsController extends Controller
{
    public function __construct(private readonly GeocodeLocationAction $geocodeLocationAction) {}

    public function geocode(GeocodeRequest $request): JsonResponse
    {
        $response = new ResponseBuilder($request);

        try {
            $location = ($this->geocodeLocationAction)(
                $request->geocodeQuery(),
                $request->geocodeCity(),
                $request->geocodeProvince(),
                $request->geocodeCountry(),
            );
            $response->setData($location);
        } catch (Exception $exception) {
            $response->setError($exception->getMessage());
        }

        return $response->json();
    }
}
