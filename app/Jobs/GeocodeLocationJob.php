<?php

declare(strict_types=1);

namespace Modules\CMS\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\ThrottlesExceptions;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Modules\CMS\Models\Location;
use Modules\CMS\Services\NominatimService;
use Throwable;

/**
 * Geocodes a Location model asynchronously using the Nominatim API.
 *
 * Dispatched to the `geocoding` queue whenever a Location's address fields change.
 * Goes through the `nominatim` rate limiter (1 request per second, shared by every worker) and keeps
 * ThrottlesExceptions to back off after failures.
 */
final class GeocodeLocationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 60, 120];

    /**
     * Unhandled exceptions allowed before the job fails. Releases by the rate limiter are not exceptions, so they
     * do not consume this budget.
     */
    public int $maxExceptions = 3;

    public function __construct(private readonly Location $location)
    {
        $this->onQueue('geocoding');
    }

    /**
     * Time-based retry bound. It takes precedence over the tries count, so a job released by the `nominatim`
     * limiter during a burst of edits waits for its slot instead of dying with MaxAttemptsExceeded.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes((int) config('services.geocoding.retry_until_minutes', 120));
    }

    /**
     * @return array<int, RateLimited|ThrottlesExceptions>
     */
    public function middleware(): array
    {
        // Nominatim enforces a 1 request/second rate limit: a limited job is released, not run.
        return [new RateLimited('nominatim'), new ThrottlesExceptions(1, 1)];
    }

    /**
     * Geocode the Location and persist the resolved coordinates.
     */
    public function handle(NominatimService $service): void
    {
        $address = (string) ($this->location->address ?? '');
        $city = (string) ($this->location->city ?? '');
        $province = (string) ($this->location->province ?? '');
        $country = (string) ($this->location->country ?? '');

        $result = $service->search($address, $city, $province, $country, 1);

        if (! $result instanceof Location) {
            return;
        }

        $geolocation = $result->geolocation;

        if (! $geolocation instanceof Point) {
            return;
        }

        $this->location->geolocation = $geolocation;
        $this->location->save();
    }

    /**
     * Log the failure without modifying the existing coordinates.
     */
    public function failed(Throwable $exception): void
    {
        Log::error('GeocodeLocationJob failed', [
            'location_id' => $this->location->getKey(),
            'error' => $exception->getMessage(),
        ]);
    }
}
