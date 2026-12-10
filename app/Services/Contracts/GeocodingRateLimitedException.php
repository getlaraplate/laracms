<?php

declare(strict_types=1);

namespace Modules\CMS\Services\Contracts;

use RuntimeException;

/**
 * Raised when the rate limiter refuses a geocoding lookup, with the seconds to wait before it is allowed again.
 */
final class GeocodingRateLimitedException extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct(sprintf('Geocoding lookup rate limited, retry in %d seconds.', $retryAfterSeconds));
    }
}
