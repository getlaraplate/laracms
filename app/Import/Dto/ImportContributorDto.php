<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Dto;

use Laraplate\CMS\Import\Support\ImportEntityNames;

/**
 * @phpstan-type ComponentsArray array<string, mixed>
 */
final readonly class ImportContributorDto
{
    /**
     * @param  ComponentsArray  $components
     * @param  ComponentsArray  $sharedComponents
     */
    public function __construct(
        public int $externalId,
        public string $name,
        public ?string $slug,
        public array $components,
        public array $sharedComponents,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $deletedAt,
        public string $sourceType,
        public string $entityName = ImportEntityNames::CONTRIBUTORS,
        public string $presetName = 'default',
        public ?string $originLabel = null,
        public ?string $originUrl = null,
        /**
         * Entity of that type the importer asks for by name; null lets the project decide.
         */
        public ?string $preferredEntityName = null,
    ) {}
}
