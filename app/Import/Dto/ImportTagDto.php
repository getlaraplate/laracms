<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Dto;

final readonly class ImportTagDto
{
    public function __construct(
        public int $externalId,
        public string $name,
        public string $slug,
        public ?string $type,
        /**
         * Position in the source, or null when the source has no order of its own: the record then
         * keeps the position it has, and a new one goes last.
         */
        public ?int $orderColumn,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $deletedAt,
        public string $sourceType,
        public ?string $originLabel = null,
        public ?string $originUrl = null,
    ) {}
}
