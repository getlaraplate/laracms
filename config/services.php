<?php

declare(strict_types=1);

return [
    'geocoding' => [
        'provider' => env('GEOCODING_PROVIDER', 'nominatim'),
        'api_key' => env('GEOCODING_API_KEY'),
        'retry_until_minutes' => (int) env('CMS_GEOCODING_RETRY_UNTIL_MINUTES', 120),
    ],
];
