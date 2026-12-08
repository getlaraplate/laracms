<?php

declare(strict_types=1);

namespace Modules\CMS\Import\Dto;

use Modules\CMS\Enums\ImportRecordDecision;

/**
 * The decision for one source record, with what a later fingerprint check needs:
 * the fingerprint of its last import and whether it was edited locally since.
 */
final readonly class ImportRecordCheck
{
    public function __construct(
        public ImportRecordDecision $decision,
        public ?string $storedFingerprint = null,
        public bool $editedLocally = false,
    ) {}
}
