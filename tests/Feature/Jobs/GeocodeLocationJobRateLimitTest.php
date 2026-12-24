<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\CMS\Jobs\GeocodeLocationJob;
use Laraplate\CMS\Models\Location;
use Laraplate\CMS\Services\NominatimService;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config(['queue.connections.database.after_commit' => false]);

    $this->failures = [];
    Event::listen(JobFailed::class, function (JobFailed $event): void {
        $this->failures[] = $event->exception::class;
    });
});

/**
 * Pushes a geocode job for a persisted location onto the database queue, the way the observer does.
 */
function push_geocode_job(): void
{
    $location = Location::withoutEvents(static fn (): Location => Location::factory()->create(['address' => 'Via Roma 1']));

    dispatch(new GeocodeLocationJob($location)->onConnection('database'));
}

/**
 * Runs the next job of the geocoding queue through the real worker, middleware included.
 */
function work_geocoding_queue(): void
{
    $options = new WorkerOptions(maxTries: 1);

    app('queue.worker')->runNextJob('database', 'geocoding', $options);
}

/**
 * Makes every queued job available again, as when its release delay has elapsed.
 */
function make_queued_jobs_available(): void
{
    DB::table('jobs')->update(['available_at' => now()->subSecond()->getTimestamp()]);
}

it('limits the nominatim limiter to one request per second', function (): void {
    $limit = RateLimiter::limiter('nominatim')(new stdClass());

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(1)
        ->and($limit->decaySeconds)->toBe(1);
});

it('runs the first geocode job of a second and releases the second one instead of running it', function (): void {
    $service = Mockery::mock(NominatimService::class);
    $service->shouldReceive('search')->once()->andReturn(null);
    app()->instance(NominatimService::class, $service);

    push_geocode_job();
    push_geocode_job();

    work_geocoding_queue();
    work_geocoding_queue();

    $remaining = DB::table('jobs')->get();

    expect($remaining)->toHaveCount(1)
        ->and($remaining->first()->reserved_at)->toBeNull()
        ->and($remaining->first()->available_at)->toBeGreaterThan(now()->getTimestamp() - 1)
        ->and($this->failures)->toBe([]);
});

it('keeps a job released by the limiter alive past its tries while retryUntil is in the future', function (): void {
    RateLimiter::hit(md5('nominatim'), 3600);

    $service = Mockery::mock(NominatimService::class);
    $service->shouldReceive('search')->never();
    app()->instance(NominatimService::class, $service);

    push_geocode_job();

    foreach (range(1, 6) as $ignored) {
        work_geocoding_queue();
        make_queued_jobs_available();
    }

    $job = DB::table('jobs')->first();

    expect($job)->not->toBeNull()
        ->and($job->attempts)->toBeGreaterThan(3)
        ->and($this->failures)->toBe([]);
});

it('sets a retry window in the future from the geocoding config', function (): void {
    config(['services.geocoding.retry_until_minutes' => 30]);

    $job = new GeocodeLocationJob(new Location());

    expect($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addMinutes(29)->getTimestamp())
        ->and($job->retryUntil()->getTimestamp())->toBeLessThanOrEqual(now()->addMinutes(30)->getTimestamp())
        ->and($job->maxExceptions)->toBe(3);
});

it('keeps a job that throws released until the retry window ends, then fails it', function (): void {
    $service = Mockery::mock(NominatimService::class);
    $service->shouldReceive('search')->andThrow(new RuntimeException('Nominatim down'));
    app()->instance(NominatimService::class, $service);

    push_geocode_job();

    foreach (range(1, 5) as $ignored) {
        Cache::flush();
        work_geocoding_queue();
        make_queued_jobs_available();
    }

    expect($this->failures)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(1);

    $this->travel(config('services.geocoding.retry_until_minutes') + 1)->minutes();
    Cache::flush();
    make_queued_jobs_available();
    work_geocoding_queue();

    expect($this->failures)->toBe([MaxAttemptsExceededException::class])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('releases a job that throws with a backoff instead of retrying every second', function (): void {
    $service = Mockery::mock(NominatimService::class);
    $service->shouldReceive('search')->andThrow(new RuntimeException('Nominatim down'));
    app()->instance(NominatimService::class, $service);

    push_geocode_job();

    foreach (range(1, 4) as $ignored) {
        RateLimiter::clear(md5('nominatim'));
        make_queued_jobs_available();
        work_geocoding_queue();
    }

    $job = DB::table('jobs')->first();

    expect($job)->not->toBeNull()
        ->and($job->available_at)->toBeGreaterThanOrEqual(now()->addMinutes(5)->getTimestamp() - 2)
        ->and($this->failures)->toBe([]);
});
