<?php

declare(strict_types=1);

namespace Laraplate\CMS\Enums;

use Laraplate\CMS\Import\Support\ImportRecordDecider;

/**
 * What an import does with one source record, decided before its detail is fetched.
 *
 * `Create`. The registry does not know it: fetch and write it.
 * `Update`. Fetch and rewrite it.
 * `Unchanged`. Its source date did not move, or its payload is the same: nothing to fetch or write.
 * `KeptLocally`. It changed in the source but was edited locally after its last import: kept, and reported.
 * `Skip`. Registered and left alone in skip mode.
 * `Verify`. The source gives no date: fetch it, then {@see ImportRecordDecider::afterMapping()}
 * compares fingerprints.
 */
enum ImportRecordDecision: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case KeptLocally = 'kept_locally';
    case Skip = 'skip';
    case Verify = 'verify';

    /**
     * Whether the record's detail has to be fetched and mapped.
     */
    public function needsFetch(): bool
    {
        return in_array($this, [self::Create, self::Update, self::Verify], true);
    }
}
