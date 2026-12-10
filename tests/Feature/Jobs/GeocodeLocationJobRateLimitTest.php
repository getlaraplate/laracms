<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Modules\CMS\Jobs\GeocodeLocationJob;
use Modules\CMS\Models\Location;
use Modules\CMS\Services\Contracts\GeocodingRateLimitedException;
use Modules\CMS\Services\NominatimService;
use Modules\CMS\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Cache::flush();
});

/**
 * Runs the job through its middleware, as a worker would, and reports whether the handler ran.
 *
 * @return array{ran: bool, released: bool}
 */
function run_geocode_job_through_middleware(GeocodeLocationJob $job): array
{
    $queue_job = Mockery::mock(Job::class);
    $released = false;
    $queue_job->shouldReceive('release')->andReturnUsing(static function () use (&$released): void {
        $released = true;
    });
    $queue_job->shouldReceive('isReleased')->andReturnUsing(static function () use (&$released): bool {
        return $released;
    });
    $queue_job->shouldReceive('isDeletedOrReleased')->andReturnUsing(static function () use (&$released): bool {
        return $released;
    });
    $queue_job->shouldReceive('attempts')->andReturn(1);
    $queue_job->shouldReceive('hasFailed')->andReturn(false);
    $queue_job->shouldReceive('isDeleted')->andReturn(false);
    $job->setJob($queue_job);

    $ran = false;
    $middleware = (new RateLimited('nominatim'));
    $middleware->handle($job, static function () use (&$ran): void {
        $ran = true;
    });

    return ['ran' => $ran, 'released' => $released];
}

it('limits the nominatim limiter to one request per second', function (): void {
    $limit = RateLimiter::limiter('nominatim')(new stdClass());

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(1)
        ->and($limit->decaySeconds)->toBe(1);
});

it('releases the second geocode job inside the same second instead of running it', function (): void {
    $location = new Location();
    $first = new GeocodeLocationJob($location);
    $second = new GeocodeLocationJob($location);

    $first_result = run_geocode_job_through_middleware($first);
    $second_result = run_geocode_job_through_middleware($second);

    expect($first_result)->toBe(['ran' => true, 'released' => false])
        ->and($second_result)->toBe(['ran' => false, 'released' => true]);
});

it('lists the rate limiter before ThrottlesExceptions on the job', function (): void {
    $job = new GeocodeLocationJob(new Location());

    expect($job->middleware()[0])->toBeInstanceOf(RateLimited::class);
});

it('sets a request and a connect timeout on every nominatim request', function (): void {
    expect(NominatimService::getInstance()->httpOptions())->toBe(['timeout' => 10, 'connect_timeout' => 3]);
});

it('releases itself when the service reports a limited lookup', function (): void {
    $service = Mockery::mock(NominatimService::class);
    $service->shouldReceive('searchOrFailWhenLimited')->once()->andThrow(new GeocodingRateLimitedException(7));

    $queue_job = Mockery::mock(Job::class);
    $queue_job->shouldReceive('release')->once()->with(7);

    $job = new GeocodeLocationJob(new Location());
    $job->setJob($queue_job);
    $job->handle($service);
});
